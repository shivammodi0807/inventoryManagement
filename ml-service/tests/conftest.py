import os
import sys
from datetime import date, timedelta

import numpy as np
import pandas as pd
import pytest

# Make main.py, db.py and models/ importable from the tests.
sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))


@pytest.fixture(autouse=True)
def isolated_model_dir(tmp_path, monkeypatch):
    """Every test saves and loads models in its own temporary folder."""
    from models import demand_predictor, lead_time_predictor

    monkeypatch.setattr(demand_predictor, "MODEL_DIR", str(tmp_path))
    monkeypatch.setattr(lead_time_predictor, "MODEL_DIR", str(tmp_path))
    return tmp_path


def make_sales(days: int, start_level: float = 10.0, end_level: float = 10.0, seed: int = 1) -> pd.DataFrame:
    """Daily sales in Prophet format (ds, y), with a weekly pattern and a linear trend."""
    rng = np.random.default_rng(seed)
    end = date.today() - timedelta(days=1)
    dates = pd.date_range(end=end, periods=days, freq="D")
    level = np.linspace(start_level, end_level, days)
    weekly = np.where(dates.dayofweek >= 5, 1.4, 1.0)
    y = np.maximum(0, np.round(level * weekly + rng.normal(0, 1, days)))
    return pd.DataFrame({"ds": dates, "y": y})


def make_orders(count: int) -> pd.DataFrame:
    """Delivered purchase orders with lead times of about 5-9 days."""
    rng = np.random.default_rng(2)
    order_dates = pd.date_range(end=date.today(), periods=count, freq="7D")
    lead = rng.integers(5, 10, count)
    return pd.DataFrame(
        {
            "order_date": order_dates,
            "expected_delivery": order_dates + pd.Timedelta(days=7),
            "actual_delivery": order_dates + pd.to_timedelta(lead, unit="D"),
        }
    )
