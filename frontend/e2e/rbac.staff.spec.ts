import { test, expect } from "@playwright/test";

test.describe("staff RBAC guards", () => {
  test("staff is blocked from /dashboard/users/new with an inline 403", async ({
    page,
  }) => {
    await page.goto("/dashboard/settings/users/new");
    await expect(page.getByText(/403\s*[—-]\s*forbidden/i)).toBeVisible();
    await expect(
      page.getByText(/permission to provision new users/i),
    ).toBeVisible();
  });

  test("staff is blocked from the users list with an inline 403", async ({
    page,
  }) => {
    await page.goto("/dashboard/settings/users");
    await expect(page.getByText(/administrative blockade/i)).toBeVisible();
    await expect(page.getByText("admin@supplysense.com")).toHaveCount(0);
  });

  test("staff can still reach their own /dashboard/account", async ({
    page,
  }) => {
    await page.goto("/dashboard/account");
    await expect(page.getByRole("heading", { name: /^account$/i })).toBeVisible();
    await expect(page.getByText("staff@supplysense.com")).toBeVisible();
  });

  test("staff can view orders, suppliers and warehouses but gets no create buttons", async ({
    page,
  }) => {
    const pages = [
      { url: "/dashboard/sales/orders", heading: "Sales Orders", button: /new sales order/i },
      { url: "/dashboard/purchase-orders", heading: "Purchase Orders", button: /create purchase order/i },
      { url: "/dashboard/suppliers", heading: "Suppliers", button: /add new supplier/i },
      { url: "/dashboard/warehouses", heading: "Warehouses", button: /add warehouse/i },
    ];
    for (const { url, heading, button } of pages) {
      await page.goto(url);
      await expect(page.getByRole("heading", { name: heading, level: 1 })).toBeVisible();
      await expect(page.locator("tbody tr").first()).toBeVisible();
      await expect(page.getByRole("button", { name: button })).toHaveCount(0);
    }
  });

  test("staff sees no links to the reports they cannot open", async ({ page }) => {
    await page.goto("/dashboard");
    await expect(page.getByText("Supply Chain Alerts")).toBeVisible();
    await expect(page.locator('a[href^="/dashboard/reports"]')).toHaveCount(0);
    await expect(page.getByRole("button", { name: "Reports" })).toHaveCount(0);
  });
});
