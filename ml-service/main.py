from datetime import date, timedelta
from typing import Optional

from fastapi import FastAPI, HTTPException
from pydantic import BaseModel, Field

import db
from models.demand_predictor import predict_demand, train_prophet_model
from models.lead_time_predictor import predict_lead_time, train_lead_time_model

app = FastAPI(title="Qollab ML Service", description="Predictive Analytics for Inventory Management")


class TrainDemandRequest(BaseModel):
    product_id: int
    horizon_days: int = Field(30, ge=1, le=365)


class TrainLeadTimeRequest(BaseModel):
    supplier_id: int


class PredictRequest(BaseModel):
    product_id: int
    horizon_days: int = Field(30, ge=1, le=365)


class PredictLeadTimeRequest(BaseModel):
    supplier_id: int
    month: Optional[int] = Field(None, ge=1, le=12)


def _db_error(exc: Exception) -> HTTPException:
    return HTTPException(status_code=503, detail=f"Database unavailable: {exc}")


@app.get("/health")
def health_check():
    return {"status": "healthy", "service": "qollab-ml"}


@app.post("/train/demand")
def train_demand(request: TrainDemandRequest):
    """
    Trains a demand forecasting model (Prophet) for a specific product
    from its daily sales history.
    """
    today = date.today()
    try:
        df = db.load_daily_demand(request.product_id, before=today)
    except db.DatabaseUnavailable as exc:
        raise _db_error(exc)

    if df.empty:
        raise HTTPException(
            status_code=422,
            detail=f"Product {request.product_id} has no sales history to train on.",
        )

    try:
        # Extend the series to yesterday (the last complete day) so recent days
        # without sales count as zero demand. Today is excluded: it isn't over yet.
        info = train_prophet_model(request.product_id, df, end_date=today - timedelta(days=1))
    except ValueError as exc:
        raise HTTPException(status_code=422, detail=str(exc))

    return {"status": "trained", "product_id": request.product_id, **info}


@app.post("/train/lead-time")
def train_lead_time(request: TrainLeadTimeRequest):
    """
    Trains a lead time prediction model (Random Forest) for a specific supplier
    from its delivered purchase orders.
    """
    try:
        df = db.load_supplier_order_history(request.supplier_id)
    except db.DatabaseUnavailable as exc:
        raise _db_error(exc)

    try:
        info = train_lead_time_model(request.supplier_id, df)
    except ValueError as exc:
        raise HTTPException(status_code=422, detail=str(exc))

    return {"status": "trained", "supplier_id": request.supplier_id, **info}


@app.post("/predict")
def predict(request: PredictRequest):
    """
    Returns daily demand predictions for a product from its trained model.
    """
    try:
        predictions = predict_demand(request.product_id, request.horizon_days)
    except FileNotFoundError as exc:
        raise HTTPException(status_code=404, detail=str(exc))

    return {
        "product_id": request.product_id,
        "model": "prophet",
        "predictions": predictions,
    }


@app.post("/predict/lead-time")
def predict_supplier_lead_time(request: PredictLeadTimeRequest):
    """
    Returns the predicted lead time (days) and its standard deviation for a supplier.
    """
    month = request.month or date.today().month
    try:
        result = predict_lead_time(request.supplier_id, month)
    except FileNotFoundError as exc:
        raise HTTPException(status_code=404, detail=str(exc))

    return {**result, "model": "random_forest", "month": month}
