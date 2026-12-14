from datetime import date, timedelta

import pandas as pd
import pytest
from conftest import make_sales
from fastapi.testclient import TestClient

import db
import main

client = TestClient(main.app)


@pytest.fixture
def sales_in_db(monkeypatch):
    """Replace the MySQL query with in-memory sales data."""

    def use(df: pd.DataFrame):
        monkeypatch.setattr(db, "load_daily_demand", lambda product_id, before=None: df)

    return use


def test_predict_returns_30_rows_and_demand_never_below_zero(sales_in_db):
    # Sales falling from 12 to 0 units/day: the trend points below zero,
    # so the raw model output goes negative and must be clipped.
    sales_in_db(make_sales(days=120, start_level=12, end_level=0))
    assert client.post("/train/demand", json={"product_id": 7}).status_code == 200

    response = client.post("/predict", json={"product_id": 7, "horizon_days": 30})

    assert response.status_code == 200
    rows = response.json()["predictions"]
    assert len(rows) == 30
    assert all(r["demand"] >= 0 and r["lower"] >= 0 and r["upper"] >= 0 for r in rows)
    # Forecast starts the day after the training data ends (today).
    assert rows[0]["date"] == date.today().isoformat()
    assert rows[-1]["date"] == (date.today() + timedelta(days=29)).isoformat()


def test_predict_without_trained_model_returns_404():
    response = client.post("/predict", json={"product_id": 999})

    assert response.status_code == 404
    assert "not found" in response.json()["detail"]


def test_train_demand_with_too_little_data_returns_422(sales_in_db):
    sales_in_db(make_sales(days=10))

    response = client.post("/train/demand", json={"product_id": 7})

    assert response.status_code == 422
    assert "at least 30 days" in response.json()["detail"]


def test_train_demand_without_sales_returns_422(sales_in_db):
    sales_in_db(pd.DataFrame(columns=["ds", "y"]))

    response = client.post("/train/demand", json={"product_id": 7})

    assert response.status_code == 422


def test_database_down_returns_503(monkeypatch):
    def fail(*args, **kwargs):
        raise db.DatabaseUnavailable("connection refused")

    monkeypatch.setattr(db, "load_daily_demand", fail)

    response = client.post("/train/demand", json={"product_id": 7})

    assert response.status_code == 503
