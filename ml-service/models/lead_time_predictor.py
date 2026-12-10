import json
import os

import joblib
import numpy as np
import pandas as pd
from sklearn.ensemble import RandomForestRegressor

# Absolute path so the service works no matter which directory it is started from.
MODEL_DIR = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "trained_models")
os.makedirs(MODEL_DIR, exist_ok=True)

MIN_ORDERS = 5
FEATURES = ['month', 'is_winter']


def _paths(supplier_id: int):
    model_path = os.path.join(MODEL_DIR, f"lead_time_supplier_{supplier_id}.pkl")
    meta_path = os.path.join(MODEL_DIR, f"lead_time_supplier_{supplier_id}_meta.json")
    return model_path, meta_path


def extract_features(df: pd.DataFrame) -> pd.DataFrame:
    """
    Extracts features for the model.
    Expected columns: order_date, expected_delivery, actual_delivery
    """
    df = df.copy()
    df['order_date'] = pd.to_datetime(df['order_date'])
    df['actual_delivery'] = pd.to_datetime(df['actual_delivery'])

    # Target: actual lead time in days
    df['actual_lead_time'] = (df['actual_delivery'] - df['order_date']).dt.days

    # Features
    df['month'] = df['order_date'].dt.month
    df['is_winter'] = df['month'].isin([11, 12, 1]).astype(int)

    # Ensure no negative lead times due to data errors
    df['actual_lead_time'] = df['actual_lead_time'].clip(lower=0)

    return df


def build_model() -> RandomForestRegressor:
    # Use RandomForest for better handling of non-linear seasonal delays.
    # oob_score=True gives an "out-of-bag" prediction for every order, made only
    # by trees that never saw that order during training.
    return RandomForestRegressor(n_estimators=50, random_state=42, oob_score=True)


def train_lead_time_model(supplier_id: int, df: pd.DataFrame) -> dict:
    """
    Trains a model to predict lead time for a supplier.
    """
    if len(df) < MIN_ORDERS:
        raise ValueError(
            f"Not enough historical orders to train model. Need at least {MIN_ORDERS} delivered orders, got {len(df)}."
        )

    df = extract_features(df)

    X = df[FEATURES]
    y = df['actual_lead_time']

    model = build_model()
    model.fit(X, y)

    model_path, meta_path = _paths(supplier_id)
    joblib.dump(model, model_path)

    # Standard deviation of lead-time errors, used for safety stock.
    # In-sample residuals of a random forest are close to zero (it memorises the
    # training data), which would make safety stock ~0. Out-of-bag residuals are an
    # honest estimate of how far real deliveries stray from the prediction.
    oob = getattr(model, "oob_prediction_", None)
    if oob is not None and not np.isnan(oob).any():
        std_dev = float(np.std(y - oob))
    else:
        std_dev = float(np.std(y))

    with open(meta_path, 'w') as f:
        json.dump({"std_dev_days": std_dev, "orders_used": int(len(df))}, f)

    return {
        "orders_used": int(len(df)),
        "mean_lead_time_days": round(float(y.mean()), 2),
        "std_dev_days": round(std_dev, 2),
    }


def predict_lead_time(supplier_id: int, current_month: int) -> dict:
    """
    Predicts the expected lead time and variance for a given supplier.
    """
    model_path, meta_path = _paths(supplier_id)

    if not os.path.exists(model_path) or not os.path.exists(meta_path):
        raise FileNotFoundError(f"Model for supplier {supplier_id} not found. Train first.")

    model = joblib.load(model_path)

    with open(meta_path, 'r') as f:
        meta = json.load(f)

    is_winter = 1 if current_month in [11, 12, 1] else 0
    X_pred = pd.DataFrame({'month': [current_month], 'is_winter': [is_winter]})

    predicted_days = float(model.predict(X_pred)[0])

    return {
        "supplier_id": supplier_id,
        "predicted_lead_time_days": round(predicted_days, 1),
        "std_dev_days": round(meta["std_dev_days"], 2)
    }
