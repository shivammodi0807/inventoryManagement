/**
 * README screenshots. Runs only on request:
 *
 *   SCREENSHOTS=1 E2E_NO_WEBSERVER=1 npx playwright test --project=screenshots
 *
 * Needs the running docker compose stack with seeded data, trained models and at
 * least one alert (see "Regenerating the screenshots" in the README). Images are
 * written to assets/screenshots/ at the repo root. Nothing on the page is hidden
 * or edited: these are the real pages.
 *
 * If no sales order has an invoice yet, the "sales order" test generates one through
 * the UI (Generate Invoice on the newest confirmed order), like a user would.
 */
import { test, expect, type Page } from "@playwright/test";
import { promises as fs } from "node:fs";
import path from "node:path";

const OUT_DIR = path.join(__dirname, "..", "..", "assets", "screenshots");
const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";
const shot = (name: string) => path.join(OUT_DIR, name);
// Sanctum only accepts the session cookie from a request that comes from the frontend,
// so API calls made from the test send the frontend's address as the Referer, as a browser does.
const API_HEADERS = { Accept: "application/json", Referer: `${process.env.E2E_BASE_URL ?? "http://localhost:3000"}/` };

test.skip(!process.env.SCREENSHOTS, "Set SCREENSHOTS=1 to regenerate the README screenshots.");

/**
 * Recharts draws its charts with a JS animation. Wait until every chart on the
 * page has rendered and its SVG markup stops changing between two checks.
 */
async function waitForChartsToSettle(page: Page, minCharts: number) {
  const charts = page.locator(".recharts-surface");
  await expect.poll(() => charts.count(), { timeout: 20_000 }).toBeGreaterThanOrEqual(minCharts);

  let previous = "";
  await expect
    .poll(
      async () => {
        const current = (await charts.evaluateAll((els) => els.map((e) => e.innerHTML).join("|"))) as string;
        const stable = current === previous && current.length > 0;
        previous = current;
        return stable;
      },
      { timeout: 20_000, intervals: [300] },
    )
    .toBe(true);
}

test("dashboard", async ({ page }) => {
  await page.goto("/dashboard");
  await waitForChartsToSettle(page, 2);
  // Full page, so both charts below the KPI cards are in the image.
  await page.screenshot({ path: shot("dashboard.png"), fullPage: true });
});

test("forecast report shows both forecast methods", async ({ page }) => {
  await page.goto("/dashboard/reports/forecast");
  const methods = page.getByTestId("forecast-method");
  await expect(methods.first()).toBeVisible({ timeout: 20_000 });

  const labels = (await methods.allInnerTexts()).map((t) => t.trim().toLowerCase());
  expect(labels, "at least one product must use the AI model").toContain("ai model");
  expect(labels, "at least one product must use the sales average").toContain("sales average");

  // Full page, so the sales-average rows further down the table are in the image too.
  await page.screenshot({ path: shot("forecast.png"), fullPage: true });
});

test("notification panel with a real alert", async ({ page }) => {
  await page.goto("/dashboard");
  await waitForChartsToSettle(page, 2);
  await page.getByRole("button", { name: "Notifications" }).click();

  // Alerts come from the app itself, e.g. `php artisan inventory:check-forecasts`.
  await expect(page.getByText(/^Upcoming Stock-out:/).first()).toBeVisible({ timeout: 10_000 });
  await page.screenshot({ path: shot("notification.png") });
});

test("purchase order list", async ({ page }) => {
  await page.goto("/dashboard/purchase-orders");
  await expect(page.getByRole("heading", { name: "Purchase Orders", level: 1 })).toBeVisible({ timeout: 20_000 });
  // The order numbers must be filled in, not blank cells.
  await expect(page.locator("tbody tr").first().getByText(/^PO-/)).toBeVisible({ timeout: 20_000 });
  await page.screenshot({ path: shot("purchase-orders.png") });
});

/** Id of a sales order that has an invoice, generating one through the UI if none exists. */
async function salesOrderWithInvoice(page: Page): Promise<number> {
  const invoices = await page.request.get(`${API_URL}/api/sales/invoices`, { headers: API_HEADERS });
  expect(invoices.ok()).toBeTruthy();
  const existing = (await invoices.json()).data?.[0];
  if (existing) return existing.sales_order_id;

  const orders = await page.request.get(`${API_URL}/api/sales/orders?status=confirmed`, { headers: API_HEADERS });
  expect(orders.ok()).toBeTruthy();
  const order = (await orders.json()).data?.[0];
  expect(order, "a confirmed sales order is needed to generate an invoice").toBeTruthy();

  await page.goto(`/dashboard/sales/orders/${order.id}`);
  await page.getByRole("button", { name: "Generate Invoice" }).click();
  await page.getByRole("button", { name: "Generate", exact: true }).click();
  await expect(page.getByText("Invoice & Payments")).toBeVisible({ timeout: 20_000 });
  return order.id;
}

test("sales order with its invoice", async ({ page }) => {
  const orderId = await salesOrderWithInvoice(page);
  await page.goto(`/dashboard/sales/orders/${orderId}`);
  await expect(page.getByRole("heading", { name: /^Order SO-/, level: 1 })).toBeVisible({ timeout: 20_000 });
  await expect(page.getByText("Invoice & Payments")).toBeVisible({ timeout: 20_000 });
  await page.screenshot({ path: shot("sales-order.png"), fullPage: true });
});

test("invoice PDF", async ({ page }, testInfo) => {
  const orderId = await salesOrderWithInvoice(page);
  await page.goto(`/dashboard/sales/orders/${orderId}`);

  // Download the PDF exactly as a user does, with the "Download Invoice" button.
  const [download] = await Promise.all([
    page.waitForEvent("download"),
    page.getByRole("button", { name: "Download Invoice" }).click(),
  ]);
  const pdfPath = testInfo.outputPath("invoice.pdf");
  await download.saveAs(pdfPath);

  // Show the downloaded file in the browser's PDF viewer and capture it.
  const pdf = await fs.readFile(pdfPath);
  expect(pdf.subarray(0, 5).toString()).toBe("%PDF-");
  await page.route("**/__invoice.pdf", (route) =>
    route.fulfill({ body: pdf, contentType: "application/pdf", headers: { "Content-Disposition": "inline" } }),
  );
  await page.goto("/__invoice.pdf");
  await page.waitForTimeout(3_000); // the PDF viewer renders after the load event
  await page.screenshot({ path: shot("invoice-pdf.png") });
});

test("purchase order detail", async ({ page }) => {
  await page.goto("/dashboard/purchase-orders");
  const firstOrder = page.locator("tbody tr").first();
  await expect(firstOrder).toBeVisible({ timeout: 20_000 });

  await firstOrder.click();
  await page.waitForURL(/\/dashboard\/purchase-orders\/\d+$/);
  await expect(page.getByRole("heading", { name: "Purchase Order", level: 1 })).toBeVisible({ timeout: 20_000 });
  // Wait for the order lines, not just the page frame.
  await expect(page.getByText(/^SKU: /).first()).toBeVisible({ timeout: 20_000 });
  await page.screenshot({ path: shot("purchase-order.png") });
});

test("roles and permissions", async ({ page }) => {
  await page.goto("/dashboard/settings/roles");
  await expect(page.getByRole("heading", { name: "Roles & Permissions" })).toBeVisible({ timeout: 20_000 });
  await expect(page.getByText("Admin", { exact: true }).first()).toBeVisible();
  await page.screenshot({ path: shot("permissions.png") });
});
