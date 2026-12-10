# Qollab

[![CI](https://github.com/shivammodi0807/inventoryManagement/actions/workflows/ci.yml/badge.svg)](https://github.com/shivammodi0807/inventoryManagement/actions/workflows/ci.yml)
![Laravel](https://img.shields.io/badge/Laravel-12.x-FF2D20?logo=laravel&logoColor=white)
![Next.js](https://img.shields.io/badge/Next.js-16.2-000000?logo=nextdotjs&logoColor=white)
![FastAPI](https://img.shields.io/badge/FastAPI-0.167-009688?logo=fastapi&logoColor=white)
![Prophet](https://img.shields.io/badge/Prophet-1.6-0668E1)
![License](https://img.shields.io/badge/License-MIT-blue.svg)

Qollab is an inventory management system built as an MCA capstone project. A Laravel 12 REST API and
a Next.js 16 dashboard cover products, multi-warehouse stock, purchase orders, sales orders, invoices
and payments, with role-based permissions and real-time notifications over WebSockets (Laravel Reverb).
A separate Python FastAPI service forecasts each product's daily demand with Prophet and each
supplier's delivery time with a Random Forest; Laravel turns these into safety stock, reorder points and
expected stock-out dates, and falls back to the 30-day sales average for any product without a current
model. On the seeded demo data, over 4 rolling two-week test windows, the forecast's average error is
25.9% lower than that sales average and 27.1% lower than repeating last week's sales
([evaluation](ml-service/EVALUATION.md)).

## Screenshots & demo

Real pages of the seeded demo, captured automatically (see [Regenerating the screenshots](#regenerating-the-screenshots)).

| Dashboard | Inventory forecast |
| --- | --- |
| [![Dashboard](assets/screenshots/dashboard.png)](assets/screenshots/dashboard.png) | [![Inventory forecast](assets/screenshots/forecast.png)](assets/screenshots/forecast.png) |
| KPI cards, stock movements and stock value by category. | Each product's 30-day demand, safety stock and days of stock left, labelled "AI model" or "Sales average". |
| **Stock-out alerts** | **Purchase order** |
| [![Notification panel](assets/screenshots/notification.png)](assets/screenshots/notification.png) | [![Purchase order detail](assets/screenshots/purchase-order.png)](assets/screenshots/purchase-order.png) |
| Real-time notifications created by the daily `inventory:check-forecasts` job. | A purchase order with its lines, supplier and actions (receive stock, export PDF). |

**Roles & permissions**

[![Roles and permissions](assets/screenshots/permissions.png)](assets/screenshots/permissions.png)

Roles with their user counts; each role's permissions are edited per resource and action.

**Demo video:** _link coming soon_

## Demo login

The seeders create three accounts (password `password` for all):

| Role | Email |
| --- | --- |
| Admin | `admin@qollab.com` |
| Manager | `manager@qollab.com` |
| Staff | `staff@qollab.com` |

These are for local demos only. See [Permission System](#permission-system) for what each role can do.

## Quick Start

### With Docker (one command)

Requires [Docker Desktop](https://www.docker.com/products/docker-desktop/) (or Docker Engine with Compose v2).

```bash
docker compose up --build
```

The first start builds the images, creates the database, seeds the demo data (users, 20 products
with 180 days of sales, 2 newly launched products, supplier deliveries) and queues a first training run of the ML models.
After a few minutes open **http://localhost:3000** and sign in with `admin@qollab.com` / `password`.

| URL | Service |
| --- | --- |
| http://localhost:3000 | Next.js frontend |
| http://localhost:8000 | Laravel API |
| http://localhost:8001/docs | FastAPI ML service (interactive API docs) |
| ws://localhost:8080 | Laravel Reverb (WebSocket) |
| localhost:3307 | MySQL (user `qollab`, password `qollab`) |

To start over with fresh demo data: `docker compose down -v && docker compose up --build`.

### Without Docker

```bash
# 1. Backend
cd backend && cp .env.example .env && composer install
php artisan key:generate && npm install
# Edit .env: set DB_DATABASE, DB_USERNAME, DB_PASSWORD
mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS QollabInventory;"
php artisan migrate --seed && php artisan storage:link

# 2. Frontend
cd ../frontend && cp .env.example .env.local && npm install
# Edit .env.local: set NEXT_PUBLIC_REVERB_APP_KEY to match backend

# 3. Run (one terminal each)
cd backend && php artisan serve              # Terminal 1 — API on :8000
cd backend && php artisan reverb:start       # Terminal 2 — WebSocket server on :8080
cd backend && php artisan queue:work         # Terminal 3 — queue worker
cd backend && php artisan schedule:work      # Terminal 4 — scheduler (nightly training, stock-out check)
cd frontend && npm run dev                   # Terminal 5 — Next.js on :3000

# 4. ML service (Python 3.12 recommended) — Terminal 6
cd ml-service && python3 -m venv venv
source venv/bin/activate          # macOS / Linux
# .\venv\Scripts\Activate.ps1     # Windows (PowerShell)
pip install -r requirements.txt
uvicorn main:app --port 8001 --reload

# 5. Train the models once, instead of waiting for the nightly run
cd backend && php artisan tinker --execute="dispatch_sync(new \App\Modules\Analytics\Jobs\TrainPredictiveModels);"
```

### Ports at a Glance (manual setup)

| Service                    | Default Port            |
| -------------------------- | ----------------------- |
| Laravel API                | `http://localhost:8000` |
| Next.js Frontend           | `http://localhost:3000` |
| Laravel Reverb (WebSocket) | `ws://localhost:8080`   |
| FastAPI ML Service         | `http://localhost:8001` |
| MySQL                      | `localhost:3306`        |

---

## Architecture

```mermaid
flowchart LR
    U["Browser<br/>Next.js 16 frontend :3000"]
    API["Laravel 12 API :8000"]
    DB[("MySQL 8")]
    Q["Queue worker<br/>(database queue)"]
    S["Scheduler<br/>02:00 train models<br/>08:00 stock-out check"]
    WS["Laravel Reverb<br/>WebSocket :8080"]
    ML["FastAPI ML service :8001<br/>Prophet + Random Forest"]

    U -- "REST, Sanctum session cookies" --> API
    U <-->|"live notifications"| WS
    API -- "broadcast events" --> WS
    API -- "read / write" --> DB
    API -- "queue jobs" --> Q
    S -- "dispatch training job" --> Q
    Q -- "HTTP: train, predict" --> ML
    ML -- "read sales and delivery history" --> DB
    Q -- "store predictions" --> DB
```

- The **frontend** is a Next.js app; the browser calls the Laravel API directly, authenticated with Sanctum SPA cookies.
- The **API** handles all business logic and reads forecasts from the `predictions` table, so pages never wait for the ML service.
- The **queue worker** runs the nightly `TrainPredictiveModels` job: it asks the ML service to retrain every model, fetches the new predictions and stores them in MySQL.
- The **ML service** reads its training data straight from MySQL and keeps trained models on disk (`ml-service/trained_models/`).
- **Reverb** pushes notifications (e.g. forecasted stock-outs, received purchase orders) to the browser in real time.

## How forecasting works

**1. Training data.** The ML service ([`ml-service/db.py`](ml-service/db.py)) reads:
- *Demand:* units sold per product per day, from non-cancelled sales orders. Days without sales count as 0; today is left out because it isn't over yet.
- *Lead time:* each supplier's fully received purchase orders, from the order date to the actual delivery date (`purchase_orders.received_at`).

**2. Demand forecast — Prophet.** One model per product, trained on its daily sales. Prophet models the trend and a weekly pattern (a yearly pattern is only used once there are 2+ years of history). It needs at least 30 days of history and predicts the next 30 days, with an 80% uncertainty interval. Predictions are rounded to whole units and never go below zero.

**3. Lead time — Random Forest.** One model per supplier, using the order month and a winter flag (Nov–Jan) as features. It needs at least 5 delivered orders. Besides the predicted lead time, it reports the standard deviation of its errors, measured on "out-of-bag" orders that each tree did not see during training. On the demo data it is not more accurate than the supplier's average lead time (see [Known Limitations](#known-limitations)).

**4. From forecast to reorder decisions** ([`ReportService::getInventoryForecast`](backend/app/Modules/Analytics/Services/ReportService.php)):

| Quantity | Formula used |
| --- | --- |
| Daily demand *d* | Average of the product's AI predictions for the next 30 days (or the sales average, see step 5) |
| Days of stock left | current stock ÷ *d* |
| Safety stock | Z × √( LT × σ<sub>d</sub>² + *d*² × σ<sub>LT</sub>² ), rounded up to whole units |
| Reorder point | LT × *d* + safety stock |

The safety stock formula covers both risks during a lead time: demand being higher than average, and the delivery being late.

- **Z = 1.65**: service-level factor. With Z = 1.65 there is about a 95% chance of not running out while waiting for a delivery.
- ***d***: average daily demand (units/day), from the AI forecast or the 30-day sales average.
- **σ<sub>d</sub>**: standard deviation of units sold per day over the last 30 complete days. Days without sales count as 0.
- **LT**: expected lead time in days, from the supplier's lead-time model (7 days if there is none).
- **σ<sub>LT</sub>**: standard deviation of that lead time in days (2 days if there is no model).

Worked example: *d* = 10 units/day, σ<sub>d</sub> = 3, LT = 7 days, σ<sub>LT</sub> = 2 days →
1.65 × √(7 × 3² + 10² × 2²) = 1.65 × √463 = 1.65 × 21.52 = 35.5 → **36 units** of safety stock,
and a reorder point of 7 × 10 + 36 = **106 units**. The API returns these four inputs for every product as `safety_stock_inputs`.

**5. Fallback to the sales average.** If a product has no AI predictions from the last 48 hours (no trained model, too little history, or the ML service was down during the nightly run), *d* is the average daily sales of the last 30 days instead. The API returns `forecast_method` (`ai_model` or `sales_average`) for every product, and the forecast page shows which one was used.

**6. How accurate is it?** [`ml-service/backtest.py`](ml-service/backtest.py) runs a rolling backtest: for 4 two-week test windows (the last 8 weeks), each method is trained only on the days before the window and compared with what was actually sold. Prophet is compared with two simple baselines: the 30-day sales average (the app's fallback) and *seasonal naive*, which predicts the same weekday's sales from one week earlier. Results on the seeded demo data, averaged over 20 products × 4 windows ([full report](ml-service/EVALUATION.md)):

| | Prophet | 30-day sales average | Seasonal naive |
| --- | ---: | ---: | ---: |
| Average error (MAE, units/day) | **2.00** | 2.70 | 2.75 |
| Average percentage error (MAPE) | **33.6%** | 44.6% | 48.9% |
| Product-windows with the lowest error | **59 of 80** | 11 of 80 | 5 of 80 |

(5 product-windows were a tie.) Prophet had the lowest average error in each of the 4 windows. The demo data is synthetic (generated with a clean weekly pattern and trend), so results on real sales would differ.

## Tests

| Suite | Tests | What it covers |
| --- | ---: | --- |
| Backend — Pest (`backend/tests`) | 110 (305 assertions) | API modules, auth and permissions, stock and purchase orders, prediction sync and fallback (with `Http::fake()`) |
| ML service — pytest (`ml-service/tests`) | 13 | Missing-date filling, refusing too little training data, `/predict` returns 30 rows that are never negative, error codes |
| Frontend E2E — Playwright (`frontend/e2e`) | 15 | Login, signup, password reset, admin pages, staff access restrictions |

All pass as of the latest commit. With the Docker stack running:

```bash
docker compose exec api ./vendor/bin/pest                # backend (in-memory SQLite, never touches MySQL)
docker compose exec ml-service python -m pytest          # ML service
cd frontend && npm ci && npx playwright install chromium
E2E_NO_WEBSERVER=1 npx playwright test                   # E2E against http://localhost:3000
```

Without Docker: `cd backend && php artisan test`, and `cd ml-service && pip install -r requirements-dev.txt && python -m pytest`.
The E2E tests need the API running with seeded data; `npm run test:e2e` starts the Next.js dev server for you.
One E2E test changes the admin's name and password and then changes them back.

Load test results are in [PERFORMANCE.md](PERFORMANCE.md).

### Regenerating the screenshots

[`frontend/e2e/screenshots.spec.ts`](frontend/e2e/screenshots.spec.ts) logs in as the admin and saves the five images above to `assets/screenshots/` (1440×900, 2× pixel density, dark theme). It only runs when `SCREENSHOTS=1` is set, so it is never part of the normal E2E run. With a freshly seeded Docker stack (the first training run has finished):

```bash
docker compose exec api php artisan inventory:check-forecasts   # creates the stock-out alerts
cd frontend
SCREENSHOTS=1 E2E_NO_WEBSERVER=1 npx playwright test --project=screenshots
```

The script fails instead of capturing a misleading image if, for example, the forecast page doesn't show both an "AI model" and a "Sales average" product or there is no alert.

---

## Table of Contents

- [Screenshots \& demo](#screenshots--demo)
- [Demo login](#demo-login)
- [Quick Start](#quick-start)
- [Architecture](#architecture)
- [How forecasting works](#how-forecasting-works)
- [Tests](#tests)
- [Overview](#overview)
- [Tech Stack](#tech-stack)
- [Prerequisites](#prerequisites)
- [Project Structure](#project-structure)
- [Installation \& Setup](#installation--setup)
  - [Step 1 — Clone the Repository](#step-1--clone-the-repository)
  - [Step 2 — Environment Configuration](#step-2--environment-configuration)
  - [Step 3 — Backend Setup](#step-3--backend-setup)
  - [Step 4 — Database Setup](#step-4--database-setup)
  - [Step 5 — AI/ML Service Setup](#step-5--aiml-service-setup)
  - [Step 6 — Frontend Setup](#step-6--frontend-setup)
  - [Step 7 — Running the Application](#step-7--running-the-application)
- [Default Credentials / Test Accounts](#default-credentials--test-accounts)
- [API Documentation](#api-documentation)
- [Scheduled Jobs \& Background Workers](#scheduled-jobs--background-workers)
- [Troubleshooting](#troubleshooting)
- [Running Tests](#running-tests)
- [Known Limitations](#known-limitations)
- [Deployment](#deployment)
- [Contributing](#contributing)
- [License](#license)

---

## Overview

### Key Features

- **Inventory Management** — Products, categories, units, multi-warehouse stock levels, stock adjustments & receiving
- **Procurement** — Purchase orders with status workflow (Draft → Submitted → Confirmed → Received / Cancelled), bulk PO creation, PDF export
- **Sales** — Customers, sales orders (Pending → Confirmed → Shipped → Delivered / Cancelled), invoicing, payment tracking
- **Supplier Management** — Supplier CRUD, product-supplier linking, supplier performance metrics
- **AI/ML Forecasting** — Demand prediction (Prophet), lead-time prediction (Random Forest), safety stock and reorder points, daily stock-out alerts, fallback to the sales average (see [How forecasting works](#how-forecasting-works))
- **PDF Export** — Purchase orders and invoices (DomPDF)
- **Real-time Notifications** — WebSocket push via Laravel Reverb, in-app notification center
- **Reports & Analytics** — Dashboard KPIs, inventory valuation, sales performance, low-stock, audit logs, supplier performance, inventory forecast
- **RBAC** — Role-based access with granular permissions per resource and action
- **Dark/Light Theme** — Full theme support via next-themes

---

## Tech Stack

| Layer                    | Technology                    | Version   |
| ------------------------ | ----------------------------- | --------- |
| **Frontend Framework**   | Next.js (App Router)          | 16.2.3    |
| **UI Library**           | React                         | 19.2.4    |
| **Styling**              | Tailwind CSS                  | 4.x       |
| **Component Library**    | shadcn/ui (Radix Nova)        | 4.3.0     |
| **State Management**     | Zustand                       | 5.x       |
| **Data Fetching**        | TanStack React Query          | 5.x       |
| **Tables**               | TanStack React Table          | 8.x       |
| **Forms**                | React Hook Form + Zod         | 7.x / 4.x |
| **Charts**               | Recharts                      | 3.x       |
| **E2E Testing**          | Playwright                    | 1.59.x    |
| **Backend Framework**    | Laravel                       | 12.x      |
| **PHP**                  | PHP                           | ≥ 8.2     |
| **Authentication**       | Laravel Sanctum (SPA cookies) | 4.x       |
| **WebSockets**           | Laravel Reverb                | 1.10.x    |
| **PDF Generation**       | barryvdh/laravel-dompdf       | 3.x       |
| **Backend Testing**      | Pest PHP                      | 3.x       |
| **Database**             | MySQL                         | 8.0+      |
| **Queue Driver**         | Database                      | —         |
| **ML Framework**         | FastAPI                       | 0.167     |
| **Demand Forecasting**   | Prophet                       | 1.6       |
| **Lead-Time Prediction** | scikit-learn (Random Forest)  | 1.10      |
| **ML Data**              | pandas                        | 3.1       |
| **Python**               | Python                        | 3.12      |
| **ML Testing**           | pytest                        | 9.x       |
| **Load Testing**         | Artillery                     | 2.x       |
| **Containers**           | Docker Compose                | v2        |

---

## Prerequisites

With Docker you only need [Docker Desktop](https://www.docker.com/products/docker-desktop/) (see [Quick Start](#quick-start)). For a manual setup, install the following tools. Verify each with the command shown.

| Tool         | Min. Version | Verify Command       | Download                                          |
| ------------ | ------------ | -------------------- | ------------------------------------------------- |
| **Node.js**  | 20.x LTS     | `node --version`     | [nodejs.org](https://nodejs.org/)                 |
| **npm**      | 10.x         | `npm --version`      | Bundled with Node.js                              |
| **PHP**      | 8.2          | `php --version`      | [php.net](https://www.php.net/downloads)          |
| **Composer** | 2.x          | `composer --version` | [getcomposer.org](https://getcomposer.org/)       |
| **MySQL**    | 8.0          | `mysql --version`    | [dev.mysql.com](https://dev.mysql.com/downloads/) |
| **Python**   | 3.12         | `python --version`   | [python.org](https://www.python.org/downloads/)   |
| **pip**      | 22.x         | `pip --version`      | Bundled with Python                               |
| **Git**      | 2.x          | `git --version`      | [git-scm.com](https://git-scm.com/)               |

> **Windows users**: Use WSL2, Git Bash, or PowerShell. The commands below use Unix-style syntax — adjust path separators where needed.
>
> **macOS users**: Install PHP via Homebrew (`brew install php`). MySQL can be installed via `brew install mysql`.

---

## Project Structure

```
Qollab/
├── backend/                    # Laravel 12 API
│   ├── app/
│   │   ├── Console/Commands/   # Artisan commands (forecast checks)
│   │   ├── Http/               # Base controller, middleware
│   │   ├── Models/             # Eloquent models (Auth, Inventory, Purchase, Sales, Supplier, Analytics)
│   │   ├── Modules/            # Domain modules (Auth, Inventory, PurchaseOrder, Sales, Supplier, Notification, Analytics); Analytics/Jobs holds the ML training job
│   │   ├── Notifications/      # Notification classes
│   │   ├── Policies/           # Authorization policies
│   │   ├── Providers/          # Service providers
│   │   └── Shared/             # Shared middleware (permission guard)
│   ├── bootstrap/              # App bootstrap & providers
│   ├── config/                 # Framework config (cors, sanctum, reverb, etc.)
│   ├── database/
│   │   ├── factories/          # Model factories
│   │   ├── migrations/         # 28 migration files
│   │   └── seeders/            # 12 seeder files (roles, users, products, demo sales history)
│   ├── routes/                 # api.php, web.php, console.php, channels.php
│   ├── tests/                  # Pest PHP tests (Feature & Unit)
│   ├── composer.json
│   └── .env.example
├── frontend/                   # Next.js 16 SPA
│   ├── app/                    # App Router pages (dashboard, auth, etc.)
│   ├── components/             # React components (UI, domain, shared)
│   ├── hooks/                  # Custom React hooks
│   ├── lib/                    # API clients, utilities, auth, echo
│   ├── types/                  # TypeScript type definitions
│   ├── e2e/                    # Playwright E2E tests
│   ├── package.json
│   └── .env.local
├── ml-service/                 # FastAPI ML micro-service
│   ├── main.py                 # FastAPI entry point (train / predict endpoints)
│   ├── db.py                   # Loads sales and delivery history from MySQL
│   ├── models/                 # Prophet demand and Random Forest lead-time models
│   ├── backtest.py             # Rolling accuracy check against two simple baselines
│   ├── EVALUATION.md           # Backtest results
│   ├── tests/                  # pytest suite
│   ├── requirements.txt        # Pinned runtime dependencies
│   └── requirements-dev.txt    # + pytest, httpx
├── load-testing/               # Artillery load test scenarios & results
│   ├── backend-scenarios.yml
│   ├── backend-processor.js    # Copies the XSRF cookie into a header, like the browser
│   └── ml-service-scenarios.yml
├── docker-compose.yml          # Full stack in one command
└── PERFORMANCE.md              # Load test results
```

---

## Installation & Setup

### Step 1 — Clone the Repository

```bash
git clone https://github.com/shivammodi0807/inventoryManagement.git
cd inventoryManagement
```

<!-- TODO: Update the clone URL if the repository is hosted elsewhere. -->

---

### Step 2 — Environment Configuration

#### Backend (`backend/.env`)

Copy the example and fill in required values:

```bash
cd backend
cp .env.example .env
```

| Variable                   | Description                       | Example Value                   | Required | Where to Obtain                                 |
| -------------------------- | --------------------------------- | ------------------------------- | -------- | ----------------------------------------------- |
| `APP_NAME`                 | Application display name          | `Qollab`                        | Yes      | Set to your project name                        |
| `APP_KEY`                  | Encryption key (auto-generated)   | `base64:...`                    | Yes      | Generated by `php artisan key:generate`         |
| `APP_URL`                  | Backend base URL                  | `http://localhost:8000`         | Yes      | Must include `:8000` for signed URLs            |
| `APP_DEBUG`                | Enable debug mode                 | `true`                          | Yes      | Set `false` in production                       |
| `FRONTEND_URL`             | Next.js SPA origin (CORS)         | `http://localhost:3000`         | Yes      | Must match your frontend URL                    |
| `DB_DATABASE`              | Database name                     | `QollabInventory`               | Yes      | Create this DB manually                         |
| `DB_USERNAME`              | Database user                     | `root`                          | Yes      | Your MySQL user                                 |
| `DB_PASSWORD`              | Database password                 | _(empty for local)_             | Yes      | Your MySQL password                             |
| `SESSION_DOMAIN`           | Cookie domain scope               | _(empty)_                       | Yes      | **Must be empty** for localhost cross-port auth |
| `SESSION_SECURE_COOKIE`    | HTTPS-only cookies                | `false`                         | Yes      | Set `true` in production                        |
| `SANCTUM_STATEFUL_DOMAINS` | Domains receiving session cookies | `localhost:3000,127.0.0.1:3000` | Yes      | Must include frontend host                      |
| `BROADCAST_CONNECTION`     | Broadcast driver                  | `reverb`                        | Yes      | Set to `log` to disable WebSockets              |
| `REVERB_APP_ID`            | Reverb application ID             | `100001`                        | Yes      | Any numeric ID                                  |
| `REVERB_APP_KEY`           | Reverb app key                    | _(random string)_               | Yes      | Generate with `openssl rand -hex 16`            |
| `REVERB_APP_SECRET`        | Reverb app secret                 | _(random string)_               | Yes      | Generate with `openssl rand -hex 16`            |
| `ML_SERVICE_URL`           | FastAPI ML service URL            | `http://localhost:8001`         | Optional | Change if ML service runs elsewhere             |
| `MAIL_MAILER`              | Mail driver                       | `log`                           | Optional | Use `smtp` for real email                       |
| `MAIL_HOST`                | SMTP host (if using smtp)         | `smtp.gmail.com`                | Optional | Your SMTP provider                              |
| `MAIL_USERNAME`            | SMTP username                     | `your-email@gmail.com`          | Optional | Your email                                      |
| `MAIL_PASSWORD`            | SMTP password                     | `your-app-password`             | Optional | Google: App Passwords (requires 2FA)            |

```env
# backend/.env — minimal required overrides
APP_NAME=Qollab
APP_URL=http://localhost:8000
FRONTEND_URL=http://localhost:3000

DB_DATABASE=QollabInventory
DB_USERNAME=root
DB_PASSWORD=

SANCTUM_STATEFUL_DOMAINS=localhost:3000,127.0.0.1:3000,localhost:8000,127.0.0.1:8000
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=100001                       # Any numeric ID
REVERB_APP_KEY=your-generated-app-key      # Run: openssl rand -hex 16
REVERB_APP_SECRET=your-generated-secret    # Run: openssl rand -hex 16
```

#### Frontend (`frontend/.env.local`)

```bash
cd ../frontend
```

Copy the example and set the Reverb app key:

```bash
cp .env.example .env.local
```

```env
NEXT_PUBLIC_API_URL="http://localhost:8000"

# Laravel Reverb (WebSocket) — must match backend .env values
NEXT_PUBLIC_REVERB_APP_KEY="your-reverb-app-key"  # Must match backend REVERB_APP_KEY
NEXT_PUBLIC_REVERB_HOST="localhost"
NEXT_PUBLIC_REVERB_PORT="8080"
NEXT_PUBLIC_REVERB_SCHEME="http"
```

| Variable                     | Description                            | Example Value           | Required |
| ---------------------------- | -------------------------------------- | ----------------------- | -------- |
| `NEXT_PUBLIC_API_URL`        | Laravel API base URL                   | `http://localhost:8000` | Yes      |
| `NEXT_PUBLIC_REVERB_APP_KEY` | Must match `REVERB_APP_KEY` in backend | _(same as backend)_     | Yes      |
| `NEXT_PUBLIC_REVERB_HOST`    | Reverb host                            | `localhost`             | Yes      |
| `NEXT_PUBLIC_REVERB_PORT`    | Reverb port                            | `8080`                  | Yes      |
| `NEXT_PUBLIC_REVERB_SCHEME`  | `http` or `https`                      | `http`                  | Yes      |

#### ML Service

The ML service reads its training data directly from MySQL using `mysql-connector-python`. It uses the same `DB_*` variable names as the backend and looks for them in this order: real environment variables, `ml-service/.env` (see `ml-service/.env.example`), then `backend/.env`. So for a local setup where `backend/.env` is already filled in, no extra configuration is needed.

The backend communicates with it via `ML_SERVICE_URL` (defined in `config/services.php`, defaults to `http://localhost:8001`).

---

### Step 3 — Backend Setup

```bash
cd backend

# Install PHP dependencies
composer install

# Generate application encryption key
php artisan key:generate

# Install Node.js dependencies (for Vite asset build & Reverb)
npm install

# Create the public/storage → storage/app/public symlink (required for product images)
php artisan storage:link
```

---

### Step 4 — Database Setup

```bash
# 1. Create the MySQL database
mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS QollabInventory CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# 2. Run all migrations (28 migration files in chronological order)
php artisan migrate

# 3. Seed the database (roles, permissions, users, categories, units, suppliers, warehouses, products)
php artisan db:seed

# — OR — run both in one command (destructive: drops all tables first)
php artisan migrate:fresh --seed
```

**Seeder execution order** (defined in `DatabaseSeeder.php`):

1. `RoleSeeder` — Creates Admin, Guest, Manager, Staff roles
2. `PermissionSeeder` — Creates granular permissions per resource
3. `RolePermissionSeeder` — Maps permissions to roles
4. `UserSeeder` — Creates 3 test accounts (see [Default Credentials](#default-credentials--test-accounts))
5. `UnitSeeder` — Units of measurement
6. `CategorySeeder` — Product categories
7. `SupplierSeeder` — Sample suppliers
8. `WarehouseSeeder` — Sample warehouses
9. `ProductSeeder` — Sample products
10. `DemoForecastDataSeeder` — 18 more products and ~180 days of sales orders for all 20 products (weekly pattern, trend, noise), 4 suppliers with ~90 purchase orders and real delivery dates, customers and stock levels. It also adds 2 "recently launched" products with only 21 days of sales: too little to train a model on, so the forecast uses their sales average. Uses a fixed random seed, so every run produces the same data; dates are counted back from today.

> **Note**: `HistoricalDataSeeder` is an older seeder that is **not** called by `DatabaseSeeder`. It writes stock-movement logs, which the ML service does not read, so it is not needed for forecasting.

---

### Step 5 — AI/ML Service Setup

Use **Python 3.12** (the version the pinned dependencies and the Docker image are tested with).

```bash
cd ml-service

# Create a Python virtual environment
python3 -m venv venv          # Windows: python -m venv venv

# Activate the virtual environment
# Linux/macOS:
source venv/bin/activate
# Windows (PowerShell):
.\venv\Scripts\Activate.ps1
# Windows (CMD):
.\venv\Scripts\activate.bat

# Install Python dependencies
pip install -r requirements.txt
```

**Dependencies installed** (pinned versions in `requirements.txt`): FastAPI, Uvicorn, pandas, NumPy, Prophet, scikit-learn, joblib, Pydantic, mysql-connector-python, python-dotenv. For the tests, install `requirements-dev.txt` instead (adds pytest and httpx).

> **Note on Prophet**: Prophet uses `cmdstanpy` as its backend. If installation fails:
>
> ```bash
> pip install cmdstanpy
> python -c "import cmdstanpy; cmdstanpy.install_cmdstan()"
> pip install prophet
> ```
>
> On Windows, you may need to install [Microsoft C++ Build Tools](https://visualstudio.microsoft.com/visual-cpp-build-tools/) first.

No model weights need to be downloaded — models are trained at runtime from database data and saved as `.pkl` files in `ml-service/trained_models/`.

---

### Step 6 — Frontend Setup

```bash
cd frontend

# Install dependencies
npm install
```

No additional code-generation steps are needed. The shadcn/ui components are already committed to the repository under `components/ui/`.

---

### Step 7 — Running the Application

#### Option A — Run All Services Manually

Open **five** terminal windows (Terminal 5 and 6 are optional):

```bash
# Terminal 1 — Backend API (http://localhost:8000)
cd backend
php artisan serve

# Terminal 2 — Queue Worker (processes background jobs)
cd backend
php artisan queue:listen --tries=1

# Terminal 3 — WebSocket Server (ws://localhost:8080)
cd backend
php artisan reverb:start

# Terminal 4 — Frontend Dev Server (http://localhost:3000)
cd frontend
npm run dev

# Terminal 5 (optional) — ML Service (http://localhost:8001)
cd ml-service
source venv/bin/activate   # or .\venv\Scripts\Activate.ps1 on Windows
uvicorn main:app --host 0.0.0.0 --port 8001 --reload

# Terminal 6 (optional) — Scheduler (runs daily forecast checks & ML training)
cd backend
php artisan schedule:work
```

> **Shortcut**: The backend `composer dev` script starts three sub-processes concurrently — the API server, queue worker, and Vite asset watcher. **It does not start Reverb or the scheduler** — those must be launched separately if needed.
>
> ```bash
> cd backend
> composer dev           # Starts server + queue + Vite
> php artisan reverb:start  # Separate terminal for WebSockets
> ```
>
> You still need to start the frontend and ML service in their own terminals.

#### Option B — Docker Compose

`docker-compose.yml` at the repository root runs the whole system:

| Service | What it runs |
| --- | --- |
| `mysql` | MySQL 8.4 (data kept in the `mysql-data` volume) |
| `api` | Laravel API on :8000 with 4 PHP workers; runs migrations and, on an empty database, seeds demo data and queues a first ML training run |
| `queue` | `php artisan queue:work` (background jobs, including model training) |
| `scheduler` | `php artisan schedule:work` (nightly training at 02:00, stock-out check at 08:00) |
| `reverb` | Laravel Reverb WebSocket server on :8080 |
| `ml-service` | FastAPI + Prophet on :8001 (trained models kept in the `ml-models` volume) |
| `frontend` | Next.js production build on :3000 |

```bash
docker compose up --build            # build and start everything (add -d to run in the background)
docker compose logs -f api queue     # follow logs
docker compose exec api php artisan migrate:fresh --seed   # reset to fresh demo data
docker compose down                  # stop (add -v to also delete the database and models)
```

The compose file contains a fixed `APP_KEY` and simple database passwords for local demos only.

#### Option C — Available Scripts

**Backend** (`composer.json` scripts):

| Command          | Description                                                     |
| ---------------- | --------------------------------------------------------------- |
| `composer dev`   | Starts API server + queue worker + Vite concurrently            |
| `composer setup` | Full setup: install, env copy, key:generate, migrate, npm build |
| `composer test`  | Runs Pest PHP test suite                                        |

**Frontend** (`package.json` scripts):

| Command               | Description                            |
| --------------------- | -------------------------------------- |
| `npm run dev`         | Starts Next.js dev server on port 3000 |
| `npm run build`       | Production build                       |
| `npm run start`       | Serves production build                |
| `npm run lint`        | Runs ESLint                            |
| `npm run test:e2e`    | Runs Playwright E2E tests              |
| `npm run test:e2e:ui` | Opens Playwright UI mode               |

---

## Default Credentials / Test Accounts

These accounts are created by `UserSeeder` when you run `php artisan db:seed`:

| Role        | Email                | Password   |
| ----------- | -------------------- | ---------- |
| **Admin**   | `admin@qollab.com`   | `password` |
| **Manager** | `manager@qollab.com` | `password` |
| **Staff**   | `staff@qollab.com`   | `password` |

All seeded accounts have pre-verified email addresses and can log in immediately.

> ⚠️ **Change these credentials** before deploying to any non-local environment.

---

## API Documentation

The backend exposes a RESTful API prefixed with `/api`. Authentication uses Laravel Sanctum SPA cookie-based sessions. All protected routes require a prior call to `GET /sanctum/csrf-cookie`.

### Core Endpoints

> This is a representative subset. See the module route files in `backend/app/Modules/*/routes.php` for the complete API.

**Authentication & Users**

| Method | Endpoint                        | Description                        | Auth |
| ------ | ------------------------------- | ---------------------------------- | ---- |
| `POST` | `/api/login`                    | Authenticate user (session cookie) | No   |
| `POST` | `/api/register`                 | Self-service signup (Guest role)   | No   |
| `POST` | `/api/logout`                   | Destroy session                    | Yes  |
| `GET`  | `/api/user`                     | Current user profile               | Yes  |
| `POST` | `/api/password/forgot`          | Request password reset email       | No   |
| `POST` | `/api/password/reset`           | Reset password with token          | No   |
| `POST` | `/api/email/verify/{id}/{hash}` | Verify email (signed URL)          | No   |
| `GET`  | `/api/users`                    | List users (admin)                 | Yes  |
| `GET`  | `/api/roles`                    | List roles                         | Yes  |

**Inventory**

| Method | Endpoint                     | Description                  | Auth |
| ------ | ---------------------------- | ---------------------------- | ---- |
| `GET`  | `/api/products`              | List products (paginated)    | Yes  |
| `POST` | `/api/products`              | Create product               | Yes  |
| `GET`  | `/api/products/low-stock`    | Products below reorder point | Yes  |
| `POST` | `/api/products/{id}/adjust`  | Adjust stock levels          | Yes  |
| `POST` | `/api/products/{id}/receive` | Receive stock                | Yes  |
| `GET`  | `/api/warehouses`            | List warehouses              | Yes  |
| `GET`  | `/api/categories`            | List categories              | Yes  |

**Procurement**

| Method  | Endpoint                            | Description                 | Auth |
| ------- | ----------------------------------- | --------------------------- | ---- |
| `GET`   | `/api/purchase-orders`              | List purchase orders        | Yes  |
| `POST`  | `/api/purchase-orders`              | Create purchase order       | Yes  |
| `POST`  | `/api/purchase-orders/quick-create` | Quick-create from low-stock | Yes  |
| `POST`  | `/api/purchase-orders/bulk`         | Bulk-create POs             | Yes  |
| `PATCH` | `/api/purchase-orders/{id}/submit`  | Submit for approval         | Yes  |
| `PATCH` | `/api/purchase-orders/{id}/confirm` | Approve PO                  | Yes  |
| `POST`  | `/api/purchase-orders/{id}/receive` | Receive stock from PO       | Yes  |
| `GET`   | `/api/purchase-orders/{id}/export`  | Export PO as PDF            | Yes  |

**Sales**

| Method | Endpoint                              | Description           | Auth |
| ------ | ------------------------------------- | --------------------- | ---- |
| `GET`  | `/api/sales/orders`                   | List sales orders     | Yes  |
| `POST` | `/api/sales/orders`                   | Create sales order    | Yes  |
| `POST` | `/api/sales/orders/{id}/confirm`      | Confirm order         | Yes  |
| `POST` | `/api/sales/orders/{id}/ship`         | Mark as shipped       | Yes  |
| `POST` | `/api/sales/orders/{id}/deliver`      | Mark as delivered     | Yes  |
| `POST` | `/api/sales/orders/{orderId}/invoice` | Generate invoice      | Yes  |
| `GET`  | `/api/sales/invoices/{id}/export`     | Export invoice as PDF | Yes  |

**Suppliers, Notifications & Reports**

| Method | Endpoint                           | Description                  | Auth |
| ------ | ---------------------------------- | ---------------------------- | ---- |
| `GET`  | `/api/suppliers`                   | List suppliers               | Yes  |
| `GET`  | `/api/suppliers/{id}/performance`  | Supplier performance metrics | Yes  |
| `GET`  | `/api/notifications`               | List notifications           | Yes  |
| `GET`  | `/api/dashboard/stats`             | Dashboard summary KPIs       | Yes  |
| `GET`  | `/api/reports/inventory-valuation` | Inventory valuation report   | Yes  |
| `GET`  | `/api/reports/sales-performance`   | Sales performance report     | Yes  |
| `GET`  | `/api/reports/inventory-forecast`  | AI-driven forecast report    | Yes  |
| `GET`  | `/api/reports/export/{type}`       | Export report as CSV/PDF     | Yes  |

### ML Service Endpoints

| Method | Endpoint             | Body                                  | Description                                                       |
| ------ | -------------------- | ------------------------------------- | ----------------------------------------------------------------- |
| `GET`  | `/health`            | –                                     | Health check                                                      |
| `POST` | `/train/demand`      | `{"product_id": 1}`                   | Train a Prophet model on the product's daily sales                |
| `POST` | `/train/lead-time`   | `{"supplier_id": 3}`                  | Train a Random Forest on the supplier's delivered orders          |
| `POST` | `/predict`           | `{"product_id": 1, "horizon_days": 30}` | Daily demand forecast (`date`, `demand`, `lower`, `upper`)      |
| `POST` | `/predict/lead-time` | `{"supplier_id": 3, "month": 12}`     | Predicted lead time and its standard deviation, in days           |

Errors: `404` if the model hasn't been trained, `422` if there is too little history to train (fewer than 30 days of sales or 5 delivered orders), `503` if MySQL is unreachable. Interactive docs: `http://localhost:8001/docs`.

### Permission System

All protected endpoints use a `permission:action,resource` middleware. Actions are `view`, `create`, `edit`, `delete`, plus domain-specific ones like `receive` (for purchase orders). Example: `permission:edit,product` guards stock adjustment routes.

The four seeded roles have these default access levels:

| Role        | Access Level                                                     |
| ----------- | ---------------------------------------------------------------- |
| **Admin**   | Full access to all resources (sealed — cannot be deleted)        |
| **Manager** | CRUD on inventory, suppliers, purchase orders; read on all       |
| **Staff**   | Read-only access to operational data                             |
| **Guest**   | Default for new signups — no permissions until admin grants them |

---

## Scheduled Jobs & Background Workers

The application uses Laravel's scheduler and database queue:

| Schedule       | Command / Job                        | Description                                                                               |
| -------------- | ------------------------------------ | ----------------------------------------------------------------------------------------- |
| Daily at 08:00 | `inventory:check-forecasts`          | Scans for products predicted to stock out within 7 days and notifies Admins/Managers      |
| Daily at 02:00 | `TrainPredictiveModels` (queued job) | Retrains demand and lead-time models for all active products/suppliers via the ML service |

To run the scheduler locally:

```bash
cd backend
php artisan schedule:work
```

The queue worker must be running to process the `TrainPredictiveModels` job:

```bash
php artisan queue:listen --tries=1
```

### ML Data Pipeline

The `TrainPredictiveModels` job (dispatched daily at 02:00 via the scheduler) iterates all active products and suppliers:

1. For each product it calls `/train/demand`, then `/predict`, and stores the 30 daily predictions in the `predictions` table (`type = demand`).
2. For each supplier it calls `/train/lead-time`, then `/predict/lead-time`, and stores one row with the predicted days and the standard deviation (`type = lead_time`, `std_dev_days`).
3. If the ML service is unreachable, the job logs it and keeps the previous predictions; if a product has no model, its old predictions are removed.

The forecast report, low-stock report and the 08:00 stock-out check read from the `predictions` table, falling back to the 30-day sales average as described in [How forecasting works](#how-forecasting-works). With Docker, a first training run is queued automatically after seeding; manually, run it once with:

```bash
cd backend
php artisan tinker --execute="dispatch_sync(new \App\Modules\Analytics\Jobs\TrainPredictiveModels);"
```

---

## Troubleshooting

| #   | Error                                                       | Cause                                          | Fix                                                                                                      |
| --- | ----------------------------------------------------------- | ---------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| 1   | `SQLSTATE[HY000] [1049] Unknown database 'QollabInventory'` | Database not created                           | `mysql -u root -p -e "CREATE DATABASE QollabInventory;"`                                                 |
| 2   | `CSRF token mismatch`                                       | Frontend not sending cookies properly          | Ensure `SANCTUM_STATEFUL_DOMAINS` includes `localhost:3000` and `SESSION_DOMAIN` is empty or `localhost` |
| 3   | `CORS: No 'Access-Control-Allow-Origin'`                    | `FRONTEND_URL` mismatch                        | Set `FRONTEND_URL=http://localhost:3000` in backend `.env`                                               |
| 4   | `419 Page Expired` on login                                 | Missing CSRF cookie                            | Ensure frontend calls `GET /sanctum/csrf-cookie` before `POST /api/login`                                |
| 5   | `Vite manifest not found`                                   | Backend Vite assets not built                  | Run `cd backend && npm run build`                                                                        |
| 6   | `Connection refused` on port 8080                           | Reverb not running                             | Run `php artisan reverb:start` or set `BROADCAST_CONNECTION=log` to disable                              |
| 7   | `ModuleNotFoundError: No module named 'prophet'`            | Prophet not installed                          | Run `pip install prophet` inside the venv. On Windows, install C++ Build Tools first                     |
| 8   | `ERROR: No matching distribution found for prophet`         | Python version without Prophet wheels          | Use Python 3.12 (the tested version), or run the ML service with Docker                                  || 9   | Frontend shows blank page / 500                             | API unreachable                                | Verify `NEXT_PUBLIC_API_URL` matches the running backend URL                                             |
| 10  | `Permission denied` errors in dashboard                     | User role lacks permission                     | Log in as `admin@qollab.com` or grant permissions via Settings → Roles                                   |
| 11  | Forecast page shows "Sales average" for every product       | Models not trained yet, or ML service down     | Start the ML service and run the training job (see [ML Data Pipeline](#ml-data-pipeline))                |

---

## Running Tests

### Backend Tests (Pest PHP)

```bash
cd backend
php artisan test
# — or —
./vendor/bin/pest
```

Tests use an **in-memory SQLite** database. `phpunit.xml` forces this (and the other test settings) even when the shell or Docker defines `DB_CONNECTION=mysql`, so your MySQL data is not affected.

### ML Service Tests (pytest)

```bash
cd ml-service
pip install -r requirements-dev.txt
python -m pytest
```

The tests use in-memory data and a temporary model folder; they don't need MySQL.

### Frontend E2E Tests (Playwright)

The E2E tests log in as the seeded users, so the Laravel API (and Reverb) must be running with seeded data, e.g. via `docker compose up`.

```bash
cd frontend

# Install Playwright browsers (first time only)
npx playwright install chromium

# Run all E2E tests (starts the Next.js dev server automatically)
npm run test:e2e

# Or test an already running frontend, e.g. the Docker one on :3000
E2E_NO_WEBSERVER=1 npx playwright test

# Run with interactive UI
npm run test:e2e:ui
```

Playwright is configured with three test projects:

- **guest** — Unauthenticated user tests (`*.guest.spec.ts`)
- **admin** — Admin user tests (`*.admin.spec.ts`)
- **staff** — Staff user tests (`*.staff.spec.ts`)

### Frontend Linting

```bash
cd frontend
npm run lint
```

### Load Testing (Artillery)

Results and the test setup are in [PERFORMANCE.md](PERFORMANCE.md).

```bash
# Install Artillery globally
npm install -g artillery

# Run backend load tests (creates one sales order per virtual user; re-seed afterwards)
cd load-testing
artillery run backend-scenarios.yml

# Run ML service load tests (models must be trained first)
artillery run ml-service-scenarios.yml
```

---

## Known Limitations

- **Demo data is synthetic.** The forecast accuracy in [EVALUATION.md](ml-service/EVALUATION.md) was measured on generated sales with a clean weekly pattern; real sales would score differently. The rolling backtest covers only the last 8 weeks.
- **The lead-time model does not beat a simple average.** In the [evaluation](ml-service/EVALUATION.md#lead-time-model) its average error is 2.19 days against 2.06 days for predicting each supplier's mean lead time, and it is better for only 1 of 4 suppliers. With only the order month and a winter flag as features, it mostly learns the supplier's average delay. Its standard deviation is still what the safety stock uses.
- **Development servers.** Docker runs `php artisan serve` (4 workers) and a single uvicorn process; production would use PHP-FPM/Octane and multiple ML workers.

---

## Deployment

### Environment Variables to Change for Production

```env
# backend/.env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.com
FRONTEND_URL=https://app.your-domain.com
SANCTUM_STATEFUL_DOMAINS=app.your-domain.com
SESSION_SECURE_COOKIE=true
SESSION_DOMAIN=.your-domain.com
REVERB_SCHEME=https
```

```env
# frontend/.env.local
NEXT_PUBLIC_API_URL=https://your-domain.com
NEXT_PUBLIC_REVERB_SCHEME="https"
NEXT_PUBLIC_REVERB_HOST="your-domain.com"
```

### Build Commands

```bash
# Backend — optimize for production
cd backend
composer install --no-dev --optimize-autoloader
php artisan config:cache
php artisan route:cache
php artisan view:cache
npm run build

# Frontend — production build
cd frontend
npm run build
npm run start   # or deploy the .next/ output to Vercel / Node server
```

### Reverse Proxy (Nginx)

A reverse proxy is recommended to serve the backend, frontend, and WebSocket connections under a single domain. Key points:

- Proxy `/api/*` and `/sanctum/*` to the Laravel backend (port 8000)
- Proxy WebSocket upgrades on port 8080 for Reverb
- Serve the Next.js app on the root domain or a subdomain
- Enable HTTPS with valid SSL certificates

---

## Contributing

1. **Fork** the repository
2. **Create** a feature branch: `git checkout -b feature/your-feature`
3. **Commit** your changes: `git commit -m "feat: add your feature"`
4. **Push** to the branch: `git push origin feature/your-feature`
5. **Open** a Pull Request against `main`

Please ensure:

- All existing tests pass (`composer test` and `npm run test:e2e`)
- New features include appropriate tests
- PHP code is formatted with Pint: `cd backend && ./vendor/bin/pint`
- TypeScript code passes ESLint: `cd frontend && npm run lint`

---

## License

This project is licensed under the **MIT License**. See the `LICENSE` file for details.
