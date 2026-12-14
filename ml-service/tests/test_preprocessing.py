from datetime import date

import pandas as pd

from models.demand_predictor import preprocess_data


def test_fills_missing_dates_with_zero_demand():
    df = pd.DataFrame(
        {
            "ds": ["2026-01-01", "2026-01-02", "2026-01-05"],
            "y": [4, 6, 3],
        }
    )

    result = preprocess_data(df)

    assert list(result["ds"].dt.strftime("%Y-%m-%d")) == [
        "2026-01-01",
        "2026-01-02",
        "2026-01-03",
        "2026-01-04",
        "2026-01-05",
    ]
    assert list(result["y"]) == [4, 6, 0, 0, 3]


def test_extends_series_to_end_date_with_zeros():
    df = pd.DataFrame({"ds": ["2026-01-01", "2026-01-02"], "y": [5, 5]})

    result = preprocess_data(df, end_date=date(2026, 1, 4))

    assert len(result) == 4
    assert list(result["y"]) == [5, 5, 0, 0]


def test_sums_duplicate_dates():
    df = pd.DataFrame({"ds": ["2026-01-01", "2026-01-01", "2026-01-02"], "y": [2, 3, 1]})

    result = preprocess_data(df)

    assert list(result["y"]) == [5, 1]


def test_empty_input_stays_empty():
    result = preprocess_data(pd.DataFrame(columns=["ds", "y"]))

    assert result.empty
