"""
Backtest: how accurate is the demand forecast on data it has never seen?

Rolling evaluation. For every product with sales history and for each of 4 test
windows of 14 days (ending 0, 14, 28 and 42 days before yesterday):
  1. Train only on the days before the window starts (same settings as production).
  2. Forecast the 14 days of the window with three methods:
       - Prophet, rounded to whole units and clipped at 0, exactly like /predict
       - 30-day average: the average daily sales of the last 30 training days,
         repeated for every day (the app's fallback)
       - Seasonal naive: each day gets the sales of the same weekday one week
         earlier. Inside the window that day is test data, so the last observed
         value of that weekday in the training data is used instead.
  3. Compare each forecast with what was actually sold.
A product is skipped in a window if it has fewer than 30 training days.

Metrics, per product and window:
  MAE  = mean absolute error, in units per day
  MAPE = mean absolute percentage error. Days with 0 actual sales are skipped,
         because a percentage error is undefined when the actual value is 0.

Lead time: for every active supplier with at least 5 delivered orders, the
Random Forest's out-of-bag error (each order predicted only by trees that did
not see it) is compared with predicting the supplier's mean lead time,
computed leave-one-out (the mean of all the supplier's other orders).

Usage (from ml-service/, with the database seeded):
    python backtest.py                    # writes EVALUATION.md
    python backtest.py --output other.md
"""

import argparse
import logging
from datetime import date, timedelta

import numpy as np
import pandas as pd

import db
from models import lead_time_predictor
from models.demand_predictor import MIN_TRAINING_DAYS, build_model, forecast_to_rows, preprocess_data

HOLDOUT_DAYS = 14
WINDOW_OFFSETS = (0, 14, 28, 42)  # days between a window's last day and yesterday
BASELINE_WINDOW_DAYS = 30
SEASON_DAYS = 7

METHODS = ("prophet", "average", "seasonal")
LABELS = {"prophet": "Prophet", "average": "30-day average", "seasonal": "Seasonal naive"}

logging.getLogger("cmdstanpy").setLevel(logging.WARNING)
logging.getLogger("prophet").setLevel(logging.WARNING)


def mae(actual: np.ndarray, predicted: np.ndarray) -> float:
    return float(np.mean(np.abs(actual - predicted)))


def mape(actual: np.ndarray, predicted: np.ndarray) -> float:
    mask = actual > 0
    if not mask.any():
        return float("nan")
    return float(np.mean(np.abs(actual[mask] - predicted[mask]) / actual[mask]) * 100)


def training_part(series: pd.DataFrame, test_start: pd.Timestamp) -> pd.DataFrame:
    """The days strictly before the test window: the only data a forecast may use."""
    return series[series["ds"] < test_start]


def seasonal_naive_forecast(series: pd.DataFrame, test_start: pd.Timestamp, horizon: int) -> np.ndarray:
    """
    Forecast day i of the window as the sales on the same weekday one week earlier.

    Only rows before test_start are read. For days in the second week of the window
    the "week earlier" day is itself in the window, so the last observed value of
    that weekday in the training data is used: train[-7 + i % 7].
    """
    train_y = training_part(series, test_start)["y"].to_numpy(dtype=float)
    if len(train_y) < SEASON_DAYS:
        raise ValueError(f"Seasonal naive needs at least {SEASON_DAYS} training days, got {len(train_y)}.")
    last_week = train_y[-SEASON_DAYS:]
    return np.array([last_week[i % SEASON_DAYS] for i in range(horizon)])


def average_forecast(series: pd.DataFrame, test_start: pd.Timestamp, horizon: int) -> np.ndarray:
    train_y = training_part(series, test_start)["y"].to_numpy(dtype=float)
    return np.full(horizon, train_y[-BASELINE_WINDOW_DAYS:].mean())


def prophet_forecast(series: pd.DataFrame, test_start: pd.Timestamp, horizon: int) -> np.ndarray:
    model = build_model()
    model.fit(training_part(series, test_start))
    future = model.make_future_dataframe(periods=horizon, include_history=False)
    # Same output as the /predict endpoint: whole units, never below zero.
    rows = forecast_to_rows(model.predict(future))
    return np.array([r["demand"] for r in rows], dtype=float)


def evaluate_window(series: pd.DataFrame, test_start: pd.Timestamp) -> dict:
    """Train on the days before test_start, test on the HOLDOUT_DAYS from test_start."""
    train_days = len(training_part(series, test_start))
    if train_days < MIN_TRAINING_DAYS:
        raise ValueError(f"only {train_days} training days, need {MIN_TRAINING_DAYS}")

    test = series[(series["ds"] >= test_start) & (series["ds"] < test_start + pd.Timedelta(days=HOLDOUT_DAYS))]
    actual = test["y"].to_numpy(dtype=float)
    forecasts = {
        "prophet": prophet_forecast(series, test_start, HOLDOUT_DAYS),
        "average": average_forecast(series, test_start, HOLDOUT_DAYS),
        "seasonal": seasonal_naive_forecast(series, test_start, HOLDOUT_DAYS),
    }
    result = {"train_days": train_days, "actual_mean": float(actual.mean())}
    for method, predicted in forecasts.items():
        result[f"{method}_mae"] = mae(actual, predicted)
        result[f"{method}_mape"] = mape(actual, predicted)
    return result


def window_starts(last_day: date) -> list:
    """First day of each test window, most recent window first."""
    return [
        pd.Timestamp(last_day - timedelta(days=offset + HOLDOUT_DAYS - 1)) for offset in WINDOW_OFFSETS
    ]


def winners(row: pd.Series) -> list:
    """Method(s) with the lowest MAE in one product-window (more than one on a tie)."""
    best = min(row[f"{m}_mae"] for m in METHODS)
    return [m for m in METHODS if np.isclose(row[f"{m}_mae"], best)]


def lead_time_backtest(orders: pd.DataFrame) -> dict:
    """
    Out-of-bag MAE of the production lead-time forest vs a leave-one-out mean.

    Orders that ended up in the bootstrap sample of every tree have no out-of-bag
    prediction; they are left out of both MAEs so the two are compared on the same orders.
    """
    if len(orders) < lead_time_predictor.MIN_ORDERS:
        raise ValueError(
            f"only {len(orders)} delivered orders, need {lead_time_predictor.MIN_ORDERS}"
        )
    df = lead_time_predictor.extract_features(orders)
    X = df[lead_time_predictor.FEATURES]
    y = df["actual_lead_time"].to_numpy(dtype=float)
    n = len(y)

    model = lead_time_predictor.build_model()
    model.fit(X, y)

    oob_trees = np.zeros(n, dtype=int)
    for in_bag in model.estimators_samples_:
        out_of_bag = np.ones(n, dtype=bool)
        out_of_bag[in_bag] = False
        oob_trees += out_of_bag
    scored = oob_trees > 0

    leave_one_out_mean = (y.sum() - y) / (n - 1)
    return {
        "orders": n,
        "orders_scored": int(scored.sum()),
        "mean_lead_time": float(y.mean()),
        "forest_mae": mae(y[scored], model.oob_prediction_[scored]),
        "baseline_mae": mae(y[scored], leave_one_out_mean[scored]),
    }


def lead_time_verdict(rows: list) -> str:
    df = pd.DataFrame(rows)
    forest, baseline = float(df["forest_mae"].mean()), float(df["baseline_mae"].mean())
    wins = int((df["forest_mae"] < df["baseline_mae"]).sum())
    change = (forest - baseline) / baseline * 100
    if forest < baseline:
        return (
            f"The Random Forest beats the supplier's mean lead time: average MAE {forest:.2f} vs "
            f"{baseline:.2f} days ({change:+.1f}%), better for {wins} of {len(df)} suppliers."
        )
    return (
        f"The Random Forest does NOT beat simply predicting the supplier's mean lead time: average MAE "
        f"{forest:.2f} vs {baseline:.2f} days ({change:+.1f}%), better for only {wins} of {len(df)} suppliers."
    )


def lead_time_section(rows: list, skipped: list) -> list:
    lines = [
        "## Lead-time model",
        "",
        "- **Model:** the production Random Forest (features: order month and a winter flag), trained on each "
        f"active supplier's fully received purchase orders. Suppliers with fewer than "
        f"{lead_time_predictor.MIN_ORDERS} delivered orders are skipped.",
        "- **Forest error:** out-of-bag MAE. Each order is predicted only by the trees that did not see it during "
        "training, so it is an honest error estimate without a separate test set.",
        "- **Baseline:** predict the supplier's mean lead time, computed leave-one-out: for each order, the mean "
        "of all the supplier's *other* orders, so the baseline never sees the order it predicts.",
        "- Orders without any out-of-bag prediction are left out of both MAEs; the table shows how many were scored.",
        "- **Overall:** simple average of the per-supplier MAEs.",
        "",
    ]
    if not rows:
        return lines + ["No supplier has enough delivered orders to evaluate.", ""]

    lines += [
        lead_time_verdict(rows),
        "",
        "| Supplier | Orders used | Orders scored | Mean lead time (days) | Forest MAE | Baseline MAE | Lower MAE |",
        "|---|---:|---:|---:|---:|---:|---|",
    ]
    for r in rows:
        winner = "Forest" if r["forest_mae"] < r["baseline_mae"] else "Mean"
        lines.append(
            f"| {r['name']} | {r['orders']} | {r['orders_scored']} | {r['mean_lead_time']:.1f} | "
            f"{r['forest_mae']:.2f} | {r['baseline_mae']:.2f} | {winner} |"
        )
    if skipped:
        lines += ["", "Skipped:", ""] + [f"- {name}: {reason}" for name, reason in skipped]
    return lines + [""]


def verdict(avg_mae: dict) -> str:
    ranked = sorted(METHODS, key=lambda m: avg_mae[m])
    best = ranked[0]
    comparisons = ", ".join(
        f"{(avg_mae[other] - avg_mae[best]) / avg_mae[other] * 100:.1f}% lower than {LABELS[other]} "
        f"({avg_mae[other]:.2f})"
        for other in ranked[1:]
    )
    sentence = (
        f"{LABELS[best]} has the lowest average MAE ({avg_mae[best]:.2f} units/day): {comparisons}."
    )
    if best != "prophet" and avg_mae["prophet"] > avg_mae["seasonal"]:
        sentence += (
            f" Prophet does not beat seasonal naive: its average MAE is "
            f"{(avg_mae['prophet'] - avg_mae['seasonal']) / avg_mae['seasonal'] * 100:.1f}% higher."
        )
    return sentence


def fmt(value: float, suffix: str = "", digits: int = 2) -> str:
    return "n/a" if np.isnan(value) else f"{value:.{digits}f}{suffix}"


def build_report(results: list, skipped: list, starts: list, lead_rows: list, lead_skipped: list) -> str:
    df = pd.DataFrame(results)
    avg_mae = {m: float(df[f"{m}_mae"].mean()) for m in METHODS}
    avg_mape = {m: float(df[f"{m}_mape"].mean()) for m in METHODS}  # NaN windows are ignored

    win_counts = {m: 0 for m in METHODS}
    ties = 0
    for _, row in df.iterrows():
        best = winners(row)
        if len(best) == 1:
            win_counts[best[0]] += 1
        else:
            ties += 1

    windows = [
        f"{s.date()} to {(s + pd.Timedelta(days=HOLDOUT_DAYS - 1)).date()}" for s in starts
    ]
    n_products = df["sku"].nunique()

    lines = [
        "# Demand forecast evaluation",
        "",
        "Generated by `ml-service/backtest.py`. Re-run it after seeding to reproduce these numbers.",
        "",
        "## Method",
        "",
        f"- **Data:** the database at run time ({date.today().isoformat()}). For the demo this is the synthetic "
        "history from `DemoForecastDataSeeder` (180 days, weekly pattern, trend and noise, fixed random seed), "
        "**not real customer data**. Results on real sales would differ.",
        f"- **Rolling evaluation:** {len(starts)} test windows of {HOLDOUT_DAYS} days each, ending "
        f"{', '.join(str(o) for o in WINDOW_OFFSETS)} days before yesterday: " + "; ".join(windows) + ". "
        "For every window each method only sees the days before the window starts. "
        f"A product is skipped in a window if it has fewer than {MIN_TRAINING_DAYS} training days.",
        "- **Prophet:** same settings and preprocessing as production; predictions rounded to whole units and "
        "clipped at 0, exactly like `/predict`.",
        f"- **30-day average:** the app's fallback, the average daily sales of the last {BASELINE_WINDOW_DAYS} "
        "training days, used as a flat forecast.",
        "- **Seasonal naive:** each test day gets the sales of the same weekday one week earlier. In the second "
        "week of a window that day is itself test data, so the last observed value of that weekday in the "
        "training data is used instead (no peeking at the test window).",
        "- **MAE:** mean absolute error in units per day (lower is better).",
        "- **MAPE:** mean absolute percentage error, skipping days with 0 actual sales (undefined there).",
        f"- **Overall:** simple average over all {len(df)} product-windows ({n_products} products × "
        f"{len(starts)} windows, minus skips).",
        "",
        "## Result",
        "",
        verdict(avg_mae),
        "",
        "| | " + " | ".join(LABELS[m] for m in METHODS) + " |",
        "|---|" + "---:|" * len(METHODS),
        "| Average MAE (units/day) | " + " | ".join(f"{avg_mae[m]:.2f}" for m in METHODS) + " |",
        "| Average MAPE | " + " | ".join(fmt(avg_mape[m], "%", 1) for m in METHODS) + " |",
        "| Product-windows with the lowest MAE | " + " | ".join(str(win_counts[m]) for m in METHODS) + " |",
        "",
    ]
    if ties:
        lines += [f"{ties} product-window(s) had a tie for the lowest MAE and are not counted as a win.", ""]

    lines += [
        "## Per window",
        "",
        "Overall MAE of each method in each test window, to show whether the result is stable.",
        "",
        "| Test window | Products | " + " | ".join(f"{LABELS[m]} MAE" for m in METHODS) + " | Lowest |",
        "|---|---:|" + "---:|" * len(METHODS) + "---|",
    ]
    for start, label in zip(starts, windows):
        w = df[df["window_start"] == start]
        if w.empty:
            continue
        w_mae = {m: float(w[f"{m}_mae"].mean()) for m in METHODS}
        lowest = LABELS[min(METHODS, key=lambda m: w_mae[m])]
        lines.append(
            f"| {label} | {len(w)} | " + " | ".join(f"{w_mae[m]:.2f}" for m in METHODS) + f" | {lowest} |"
        )

    lines += [
        "",
        "## Per product",
        "",
        "Averaged over the windows the product was tested in.",
        "",
        "| Product | Windows | Avg actual/day | " + " | ".join(f"{LABELS[m]} MAE" for m in METHODS)
        + " | " + " | ".join(f"{LABELS[m]} MAPE" for m in METHODS) + " | Lowest MAE |",
        "|---|---:|---:|" + "---:|" * (2 * len(METHODS)) + "---|",
    ]
    for sku, p in df.groupby("sku", sort=False):
        p_mae = {m: float(p[f"{m}_mae"].mean()) for m in METHODS}
        p_mape = {m: float(p[f"{m}_mape"].mean()) for m in METHODS}
        lowest = LABELS[min(METHODS, key=lambda m: p_mae[m])]
        lines.append(
            f"| {sku} | {len(p)} | {p['actual_mean'].mean():.1f} | "
            + " | ".join(f"{p_mae[m]:.2f}" for m in METHODS) + " | "
            + " | ".join(fmt(p_mape[m], "%", 1) for m in METHODS) + f" | {lowest} |"
        )

    if skipped:
        lines += ["", "## Skipped", ""] + [f"- {sku}, window {label}: {reason}" for sku, label, reason in skipped]

    lines += [""] + lead_time_section(lead_rows, lead_skipped)

    lines += [
        "## Limitations",
        "",
        "- The demo data comes from a generator with a clean weekly pattern and a smooth trend, which suits "
        "both Prophet and seasonal naive. Real sales have promotions, stock-outs and holidays that this data "
        "does not contain.",
        f"- {len(starts)} windows of {HOLDOUT_DAYS} days cover the last {len(starts) * HOLDOUT_DAYS} days only; "
        "seasonal effects longer than that (e.g. yearly) are not tested.",
        "- Prophet is retrained for every window, but its settings were not tuned per product.",
    ]
    if lead_rows:
        counts = [r["orders"] for r in lead_rows]
        lines.append(
            f"- The lead-time model only knows the order month, and each evaluated supplier has only "
            f"{min(counts)}-{max(counts)} delivered orders, so its evaluation rests on small samples."
        )
    lines.append("")
    return "\n".join(lines)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--output", default="EVALUATION.md")
    args = parser.parse_args()

    today = date.today()
    last_day = today - timedelta(days=1)
    starts = window_starts(last_day)
    results, skipped = [], []

    for product_id, sku, name in db.load_products_with_sales():
        series = preprocess_data(db.load_daily_demand(product_id, before=today), end_date=last_day)
        for start in starts:
            label = f"{start.date()}"
            try:
                result = evaluate_window(series, start)
            except ValueError as exc:
                skipped.append((sku, label, str(exc)))
                continue
            results.append({"sku": sku, "name": name, "window_start": start, **result})
            print(
                f"{sku:16} {label}  Prophet {result['prophet_mae']:5.2f}  "
                f"average {result['average_mae']:5.2f}  seasonal {result['seasonal_mae']:5.2f}"
            )

    if not results:
        raise SystemExit("No product has enough history to backtest. Seed the database first.")

    lead_rows, lead_skipped = [], []
    for supplier_id, name in db.load_active_suppliers():
        try:
            row = lead_time_backtest(db.load_supplier_order_history(supplier_id))
        except ValueError as exc:
            lead_skipped.append((name, str(exc)))
            continue
        lead_rows.append({"name": name, **row})
        print(f"{name:28} forest MAE {row['forest_mae']:5.2f}  mean MAE {row['baseline_mae']:5.2f}")

    report = build_report(results, skipped, starts, lead_rows, lead_skipped)
    with open(args.output, "w", encoding="utf-8") as f:
        f.write(report)
    print(f"\nWrote {args.output}")


if __name__ == "__main__":
    main()
