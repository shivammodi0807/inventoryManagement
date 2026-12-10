import os

import pytest

from conftest import make_orders, make_sales
from models.demand_predictor import train_prophet_model
from models.lead_time_predictor import predict_lead_time, train_lead_time_model


def test_demand_training_refuses_less_than_30_days(isolated_model_dir):
    with pytest.raises(ValueError, match="at least 30 days"):
        train_prophet_model(1, make_sales(days=20))

    assert not os.path.exists(isolated_model_dir / "demand_product_1.pkl")


def test_demand_training_saves_model_with_enough_data(isolated_model_dir):
    info = train_prophet_model(1, make_sales(days=60))

    assert info["training_days"] == 60
    assert os.path.exists(isolated_model_dir / "demand_product_1.pkl")


def test_lead_time_training_refuses_fewer_than_5_orders():
    with pytest.raises(ValueError, match="at least 5"):
        train_lead_time_model(1, make_orders(4))


def test_lead_time_prediction_has_positive_days_and_spread():
    train_lead_time_model(1, make_orders(12))

    result = predict_lead_time(1, current_month=6)

    assert 5 <= result["predicted_lead_time_days"] <= 9
    # Out-of-bag spread: must not collapse to ~0 like in-sample errors would.
    assert result["std_dev_days"] > 0.5
