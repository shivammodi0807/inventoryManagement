# Performance and Load Testing Report

Load tests of the SupplySense ML service and Laravel API, re-run on 2026-12-10 against the real
forecasting endpoints. The earlier version of this report measured placeholder ML endpoints
that returned two hard-coded dates, so its ML numbers (3 ms mean latency) did not describe
the real service and have been replaced.

## Test environment

| | |
|---|---|
| Machine | Windows 11 laptop, Docker Desktop 29.7 with 8 CPUs and 11.5 GiB RAM available to Docker |
| Setup | The `docker compose` stack from this repo: MySQL 8.4, Laravel API (`php artisan serve`, 4 workers), FastAPI ML service (1 uvicorn process) |
| Data | Seeded demo data (`DemoForecastDataSeeder`), models trained for all 20 products |
| Tool | Artillery 2.0.34, running in a container on the same Docker network |
| Scenarios | `load-testing/ml-service-scenarios.yml`, `load-testing/backend-scenarios.yml` |
| Raw results | `load-testing/ml-results.json` (ML run 4), `load-testing/backend-results.json` |

Everything runs on one laptop, so the load generator, database and services compete for the
same CPUs. Treat the numbers as a relative picture of this setup, not production capacity.

## Summary

| Component | Result |
|---|---|
| ML service `/predict` | 900 virtual users, 1,800 requests, **0 errors** in all 4 runs. Typical median **~37 ms**, p95 **150–220 ms**; one of four runs was much slower (see below). |
| Laravel API | 420 virtual users (full login-and-order flow), 2,520 requests, **0 errors**. Median 51 ms over all requests; login median 302 ms. |
| Frontend | Not re-tested; the Lighthouse scores below are from the earlier audit. |

## 1. ML service (FastAPI + Prophet)

**Scenario:** each virtual user calls `GET /health` then `POST /predict` for a random product
(1–20), 30-day horizon. 5 users/s for 30 s, then ramping from 5 to 20 users/s over 60 s:
900 users, 1,800 requests per run.

`/predict` loads the product's trained Prophet model from disk and runs it, so this measures
real model inference. Training (`/train/demand`) is not in the load test: it runs once a night
from the Laravel scheduler, not per user request.

| Run | Errors | `/predict` mean | median | p95 | p99 | max |
|---|---:|---:|---:|---:|---:|---:|
| 1 | 0 | – * | – * | – * | – * | – * |
| 2 | 0 | 574 ms | 187 ms | 1,557 ms | 1,901 ms | 2,071 ms |
| 3 | 0 | 70 ms | 38 ms | 219 ms | 334 ms | 547 ms |
| 4 | 0 | 56 ms | 37 ms | 150 ms | 198 ms | 309 ms |

\* Run 1 did not yet split results per endpoint. Its combined `/health` + `/predict` numbers
were mean 27 ms, median 28 ms, p95 97 ms, p99 153 ms.

Without load, a single `/predict` call takes a median of 38 ms (20 sequential calls, one per product).

**Run 2 was an outlier.** Its slowdown did not line up with the ramp-up phase (the 10-second
intervals were slow early and late alike), and runs 3 and 4 with the same load were fast.
The most likely cause is other load on the laptop at the time, but this was not confirmed.

**Limits of the current design:** the service runs one uvicorn process, and Prophet
inference is CPU-bound Python, so requests are effectively handled one core at a time.
More uvicorn workers (`--workers N`) would be the first step for higher load.

### Training time

| Operation | Time |
|---|---|
| `POST /train/demand` for one product (180 days of history), 5 calls | 46–65 ms each |
| Nightly `TrainPredictiveModels` job: 20 demand models + 4 lead-time models, including syncing predictions to MySQL | ~3.1 s total |

## 2. Laravel API

**Scenario:** each virtual user does the same as the frontend: fetch the CSRF cookie, log in,
load dashboard stats, products and sales orders, then create a sales order.
2 users/s for 30 s, then ramping from 2 to 10 users/s over 60 s: 420 users, 2,520 requests.

| Endpoint | Requests | Errors | Median | p95 | p99 |
|---|---:|---:|---:|---:|---:|
| `GET /sanctum/csrf-cookie` | 420 | 0 | 22 ms | 144 ms | 392 ms |
| `POST /api/login` | 420 | 0 | 302 ms | 469 ms | 620 ms |
| `GET /api/dashboard/stats` | 420 | 0 | 33 ms | 136 ms | 327 ms |
| `GET /api/products` | 420 | 0 | 49 ms | 128 ms | 392 ms |
| `GET` + `POST /api/sales/orders` ** | 840 | 0 | 50 ms | 138 ms | 369 ms |
| **All requests** | **2,520** | **0** | **51 ms** | **347 ms** | **469 ms** |

\** Artillery groups the list and create calls under one URL.

Login is the slowest call by design: password hashing uses bcrypt with 12 rounds
(`BCRYPT_ROUNDS=12`), which deliberately costs ~250 ms of CPU per attempt.

### What was fixed to get these numbers

1. **The old scenario never logged in.** Laravel Sanctum only starts a session for requests
   that come from the frontend's origin and carry an `X-XSRF-TOKEN` header. The old scenario
   sent neither, so every login failed with HTTP 500 ("Session store not set") and every
   following request with 401. The earlier report blamed bcrypt for its timeouts, but logins
   were not succeeding at all. The scenario now sends the frontend's `Origin`/`Referer`, and
   `load-testing/backend-processor.js` copies the `XSRF-TOKEN` cookie into the header like
   axios does in the browser.
2. **One PHP worker was the bottleneck.** With logins working, `php artisan serve` with its
   default single worker still failed 325 of 420 virtual users (10-second socket timeouts):
   every request waited behind every ~250 ms login. Running 4 workers
   (`PHP_CLI_SERVER_WORKERS=4` with `--no-reload`, now set in `docker-compose.yml`) brought
   failures to 0. A first attempt that set only `PHP_CLI_SERVER_WORKERS` had no effect,
   because Laravel ignores it without `--no-reload`; that run was discarded.

| API configuration | Virtual users failed | Login median |
|---|---:|---:|
| 1 worker (`php artisan serve` default) | 325 / 420 | 584 ms (completed logins only) |
| 4 workers | 0 / 420 | 302 ms |

`php artisan serve` is still a development server. A production deployment would use
Nginx + PHP-FPM or Laravel Octane.

## 3. Frontend (Lighthouse) — from the earlier audit, not re-run

These scores come from the original audit (desktop emulation) and were not re-measured
for this report.

| Page | Accessibility | Best Practices | SEO |
| :--- | :---: | :---: | :---: |
| Dashboard | 91 | 100 | 100 |
| Inventory | 98 | 100 | 100 |
| Sales Orders | 96 | 100 | 100 |

## How to reproduce

```bash
docker compose up --build -d                      # starts and seeds the stack
docker compose exec api php artisan tinker --execute="dispatch_sync(new \App\Modules\Analytics\Jobs\TrainPredictiveModels);"
npx artillery run load-testing/ml-service-scenarios.yml --output load-testing/ml-results.json
npx artillery run load-testing/backend-scenarios.yml   --output load-testing/backend-results.json
```

The backend scenario creates one sales order per virtual user (dated 2026-05-10, outside the
seeded 180-day history). Re-seed afterwards (`php artisan migrate:fresh --seed`) to return to
the clean demo data.
