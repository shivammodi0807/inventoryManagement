"""
Data access for the ML service.

Reads training data straight from the Laravel MySQL database. Table and column
names come from the Laravel migrations in backend/database/migrations:

  sales_orders        (id, status, order_date, deleted_at)
  sales_order_items   (sales_order_id, product_id, quantity)
  purchase_orders     (supplier_id, status, order_date, exp_delivery,
                       received_at, deleted_at)

Connection settings use the same DB_* variable names as backend/.env. They are
read from the environment, then ml-service/.env, then ../backend/.env, so a
local setup works without duplicating credentials.
"""

import os
from datetime import date
from pathlib import Path
from typing import Optional

import mysql.connector
import pandas as pd
from dotenv import load_dotenv

_SERVICE_DIR = Path(__file__).resolve().parent

# Real environment variables win; .env files only fill in what is missing.
load_dotenv(_SERVICE_DIR / ".env")
load_dotenv(_SERVICE_DIR.parent / "backend" / ".env")


class DatabaseUnavailable(Exception):
    """Raised when MySQL cannot be reached."""


def _connect():
    try:
        return mysql.connector.connect(
            host=os.getenv("DB_HOST", "127.0.0.1"),
            port=int(os.getenv("DB_PORT", "3306")),
            database=os.getenv("DB_DATABASE", "QollabInventory"),
            user=os.getenv("DB_USERNAME", "root"),
            password=os.getenv("DB_PASSWORD", ""),
            connection_timeout=5,
        )
    except mysql.connector.Error as exc:
        raise DatabaseUnavailable(str(exc)) from exc


def _query(sql: str, params: tuple) -> list:
    conn = _connect()
    try:
        cursor = conn.cursor()
        cursor.execute(sql, params)
        rows = cursor.fetchall()
        cursor.close()
        return rows
    except mysql.connector.Error as exc:
        raise DatabaseUnavailable(str(exc)) from exc
    finally:
        conn.close()


def load_daily_demand(product_id: int, before: Optional[date] = None) -> pd.DataFrame:
    """
    Daily units sold for one product, in Prophet's format: columns ds (date), y (units).

    Only non-cancelled, non-deleted sales orders count. If `before` is given, only
    days strictly before it are returned (used to leave out today's unfinished day).
    Days with no sales are missing here; demand_predictor.preprocess_data fills them with 0.
    """
    rows = _query(
        """
        SELECT so.order_date AS ds, SUM(soi.quantity) AS y
        FROM sales_order_items soi
        JOIN sales_orders so ON so.id = soi.sales_order_id
        WHERE soi.product_id = %s
          AND so.status <> 'cancelled'
          AND so.deleted_at IS NULL
          AND so.order_date < %s
        GROUP BY so.order_date
        ORDER BY so.order_date
        """,
        (product_id, before or date.max),
    )
    df = pd.DataFrame(rows, columns=["ds", "y"])
    if not df.empty:
        df["ds"] = pd.to_datetime(df["ds"])
        df["y"] = df["y"].astype(float)
    return df


def load_products_with_sales() -> list:
    """[(product_id, sku, name)] for every product that has at least one non-cancelled sale."""
    return _query(
        """
        SELECT DISTINCT p.id, p.sku, p.name
        FROM products p
        JOIN sales_order_items soi ON soi.product_id = p.id
        JOIN sales_orders so ON so.id = soi.sales_order_id
        WHERE so.status <> 'cancelled' AND so.deleted_at IS NULL AND p.deleted_at IS NULL
        ORDER BY p.id
        """,
        (),
    )


def load_active_suppliers() -> list:
    """[(supplier_id, name)] for every active supplier, as the Laravel training job uses."""
    return _query("SELECT id, name FROM suppliers WHERE is_active = 1 ORDER BY id", ())


def load_supplier_order_history(supplier_id: int) -> pd.DataFrame:
    """
    Delivered purchase orders for one supplier: order_date, expected_delivery,
    actual_delivery. Only fully received orders have an actual delivery date.
    """
    rows = _query(
        """
        SELECT order_date, exp_delivery AS expected_delivery, DATE(received_at) AS actual_delivery
        FROM purchase_orders
        WHERE supplier_id = %s
          AND status = 'received'
          AND received_at IS NOT NULL
          AND deleted_at IS NULL
        ORDER BY order_date
        """,
        (supplier_id,),
    )
    return pd.DataFrame(rows, columns=["order_date", "expected_delivery", "actual_delivery"])
