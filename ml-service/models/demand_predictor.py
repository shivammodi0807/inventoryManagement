import os
from datetime import date

import joblib
import pandas as pd
from prophet import Prophet

# Absolute path so the service works no matter which directory it is started from.
MODEL_DIR = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "trained_models")
os.makedirs(MODEL_DIR, exist_ok=True)

MIN_TRAINING_DAYS = 30


def _model_path(product_id: int) -> str:
    return os.path.join(MODEL_DIR, f"demand_product_{product_id}.pkl")


def preprocess_data(df: pd.DataFrame, end_date: date | None = None) -> pd.DataFrame:
    """
    Fills in missing dates with 0 demand.
    Input df should have columns: 'ds' (date), 'y' (demand).

    If end_date is given, the series is extended up to that date with zeros, so a
    product that stopped selling is not forecast as if its last sale was yesterday.
    """
    if df.empty:
        return df

    df = df.copy()
    df["ds"] = pd.to_datetime(df["ds"])
    df = df.groupby("ds", as_index=False)["y"].sum()

    min_date = df["ds"].min()
    max_date = df["ds"].max()
    if end_date is not None:
        max_date = max(max_date, pd.Timestamp(end_date))
    all_dates = pd.date_range(start=min_date, end=max_date, freq="D")

    df = df.set_index("ds").reindex(all_dates, fill_value=0)
    df.index.name = "ds"
    return df.reset_index()


def build_model() -> Prophet:
    return Prophet(
        # 'auto' lets Prophet switch yearly seasonality on only when there are
        # 2+ years of history. Forcing it on with ~6 months of data makes the
        # model invent a yearly curve it has never seen.
        yearly_seasonality="auto",
        weekly_seasonality=True,
        daily_seasonality=False,
        changepoint_prior_scale=0.05,
    )


def fit_model(df: pd.DataFrame, end_date: date | None = None) -> Prophet:
    """Preprocesses and fits a Prophet model without saving it (also used by the backtest)."""
    df = preprocess_data(df, end_date)

    if len(df) < MIN_TRAINING_DAYS:
        raise ValueError(
            f"Not enough data to train Prophet model. Need at least {MIN_TRAINING_DAYS} days, got {len(df)}."
        )

    model = build_model()
    model.fit(df)
    return model


def train_prophet_model(product_id: int, df: pd.DataFrame, end_date: date | None = None) -> dict:
    """
    Trains a Prophet model for a specific product and saves it to disk.
    """
    model = fit_model(df, end_date)
    joblib.dump(model, _model_path(product_id))

    history = model.history
    return {
        "training_days": int(len(history)),
        "first_date": history["ds"].min().strftime("%Y-%m-%d"),
        "last_date": history["ds"].max().strftime("%Y-%m-%d"),
    }


def forecast_to_rows(forecast: pd.DataFrame) -> list:
    """Converts Prophet output to rows; demand can never be negative."""
    results = []
    for _, row in forecast.iterrows():
        results.append(
            {
                "date": row["ds"].strftime("%Y-%m-%d"),
                "demand": max(0, int(round(row["yhat"]))),
                "lower": max(0, int(round(row["yhat_lower"]))),
                "upper": max(0, int(round(row["yhat_upper"]))),
            }
        )
    return results


def predict_demand(product_id: int, horizon_days: int = 30) -> list:
    """
    Loads trained model and generates predictions for the days after its training data.
    """
    model_path = _model_path(product_id)

    if not os.path.exists(model_path):
        raise FileNotFoundError(f"Model for product {product_id} not found. Train first.")

    model = joblib.load(model_path)

    future = model.make_future_dataframe(periods=horizon_days, include_history=False)
    forecast = model.predict(future)

    return forecast_to_rows(forecast)
