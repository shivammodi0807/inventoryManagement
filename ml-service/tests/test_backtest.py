import numpy as np
import pandas as pd

from backtest import HOLDOUT_DAYS, mae, seasonal_naive_forecast

WEEKLY = [5, 3, 4, 6, 8, 12, 10]  # Monday..Sunday


def weekly_series(days: int) -> pd.DataFrame:
    """Daily sales that repeat exactly every week."""
    dates = pd.date_range("2026-01-05", periods=days, freq="D")  # starts on a Monday
    return pd.DataFrame({"ds": dates, "y": [float(WEEKLY[d.dayofweek]) for d in dates]})


def test_seasonal_naive_is_exact_on_a_pure_weekly_pattern():
    series = weekly_series(70)
    test_start = series["ds"].iloc[-HOLDOUT_DAYS]
    actual = series["y"].iloc[-HOLDOUT_DAYS:].to_numpy()

    predicted = seasonal_naive_forecast(series, test_start, HOLDOUT_DAYS)

    assert mae(actual, predicted) == 0


def test_seasonal_naive_never_reads_the_test_window():
    series = weekly_series(70)
    test_start = series["ds"].iloc[-HOLDOUT_DAYS]
    # Poison the test window: if any of these values were read, the forecast would change.
    series.loc[series["ds"] >= test_start, "y"] = np.nan

    predicted = seasonal_naive_forecast(series, test_start, HOLDOUT_DAYS)

    assert not np.isnan(predicted).any()
    # Both weeks of the window repeat the last training week, aligned by weekday.
    expected = [WEEKLY[d.dayofweek] for d in pd.date_range(test_start, periods=HOLDOUT_DAYS, freq="D")]
    assert predicted.tolist() == expected
