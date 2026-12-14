import { test, expect } from "@playwright/test";

test.describe("public / unauthenticated routes", () => {
  test("/dashboard redirects an unauthenticated user to /login", async ({
    page,
  }) => {
    await page.goto("/dashboard");
    await expect(page).toHaveURL(/\/login(\?|$)/);
    await expect(page.getByRole("button", { name: /sign in/i })).toBeVisible();
  });

  test("login page links to the signup form", async ({ page }) => {
    await page.goto("/login");
    await page.getByRole("link", { name: /create one/i }).click();

    await expect(page).toHaveURL(/\/signup$/);
    await expect(page.getByText("Create your account", { exact: true })).toBeVisible();
    await expect(page.getByLabel(/full name/i)).toBeVisible();
    await expect(page.getByLabel(/^email$/i)).toBeVisible();
    await expect(page.getByRole("button", { name: /create account/i })).toBeVisible();
  });

  test("forgot-password page renders and accepts a known email", async ({
    page,
  }) => {
    await page.goto("/forgot-password");
    await expect(
      page.getByText("Forgot your password?", { exact: true }),
    ).toBeVisible();

    await page.getByLabel(/email/i).fill("admin@supplysense.com");
    await page.getByRole("button", { name: /send reset link/i }).click();

    await expect(
      page.getByText(/if an account exists for that email/i),
    ).toBeVisible();
  });

  test("forgot-password returns the same generic message for unknown emails", async ({
    page,
  }) => {
    await page.goto("/forgot-password");
    await page.getByLabel(/email/i).fill("nobody@supplysense.test");
    await page.getByRole("button", { name: /send reset link/i }).click();

    await expect(
      page.getByText(/if an account exists for that email/i),
    ).toBeVisible();
  });

  test("login form rejects invalid credentials", async ({ page }) => {
    await page.goto("/login");
    await page.getByLabel(/email/i).fill("admin@supplysense.com");
    await page.getByLabel("Password", { exact: true }).fill("wrong-password");
    await page.getByRole("button", { name: /sign in/i }).click();

    await expect(page).toHaveURL(/\/login(\?|$)/);
    await expect(
      page.getByText(/credentials|invalid|incorrect|do not match/i).first(),
    ).toBeVisible();
  });
});
