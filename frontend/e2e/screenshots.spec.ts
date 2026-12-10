/**
 * README screenshots. Runs only on request:
 *
 *   SCREENSHOTS=1 E2E_NO_WEBSERVER=1 npx playwright test --project=screenshots
 *
 * Needs the running docker compose stack with seeded data, trained models and at
 * least one alert (see "Regenerating the screenshots" in the README). Images are
 * written to assets/screenshots/ at the repo root. Nothing on the page is hidden
 * or edited: these are the real pages.
 */
import { test, expect, type Page } from "@playwright/test";
import path from "node:path";

const OUT_DIR = path.join(__dirname, "..", "..", "assets", "screenshots");
const shot = (name: string) => path.join(OUT_DIR, name);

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
