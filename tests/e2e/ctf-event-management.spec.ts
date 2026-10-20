import { expect, test, type Page } from "@playwright/test";
import AxeBuilder from "@axe-core/playwright";
import { execFileSync } from "child_process";
import { mkdirSync, readFileSync } from "fs";

let fixture: Record<string, string | number>;
const evidenceDir = "report_artifacts/ctf-flagship-3g";
const e2eEnv = {
    ...process.env,
    APP_ENV: "e2e",
    DB_DATABASE: "awareness_e2e",
    DB_OWNER_DATABASE: "awareness_e2e",
    CTF_FLAG_VERIFICATION_KEY_V1: "ctf-e2e-verification-key-v1-only-32-bytes",
};

async function login(page: Page) {
    await page.context().clearCookies();
    await page.goto("/login");
    await page.getByLabel("Work Email").fill(String(fixture.eventAdminEmail));
    await page.locator('input[type="password"]').fill(String(fixture.password));
    await page.getByRole("button", { name: "Sign In", exact: true }).click();
    await page.waitForURL("**/dashboard");
}

function localDateTime(offsetHours: number) {
    const date = new Date(Date.now() + offsetHours * 60 * 60 * 1000);
    const local = new Date(date.getTime() - date.getTimezoneOffset() * 60_000);
    return local.toISOString().slice(0, 16);
}

async function createEvent(
    page: Page,
    title: string,
    mode: "Individual" | "Team",
) {
    await page.getByRole("link", { name: "CTF Events" }).click();
    await expect(
        page.getByRole("heading", { name: "Tenant CTF Events" }),
    ).toBeVisible();
    await page.screenshot({
        path: `${evidenceDir}/01-event-list.png`,
        fullPage: true,
    });
    await page.getByRole("link", { name: "Buat Event" }).first().click();
    await expect(
        page.getByRole("heading", { name: "Buat Event draft" }),
    ).toBeVisible();
    await page.screenshot({
        path: `${evidenceDir}/02-create-event.png`,
        fullPage: true,
    });
    await page.getByLabel("Judul").fill(title);
    await page.getByRole("radio", { name: new RegExp(`^${mode}`) }).check();
    await page.getByLabel("Mulai").fill(localDateTime(2));
    await page.getByLabel("Selesai").fill(localDateTime(4));
    await page.getByRole("button", { name: "Buat Event draft" }).click();
    await expect(page.getByRole("heading", { name: title })).toBeVisible();
}

test.beforeEach(async ({}, testInfo) => {
    test.skip(
        testInfo.project.name !== "authenticated",
        "Matriks Event dijalankan deterministik pada desktop lalu viewport diuji eksplisit.",
    );
    execFileSync("php", ["artisan", "ctf:e2e-fixture"], {
        env: e2eEnv,
        stdio: "pipe",
    });
    fixture = JSON.parse(readFileSync("tests/e2e/.fixtures/ctf.json", "utf-8"));
    mkdirSync(evidenceDir, { recursive: true });
});

test("Tenant Admin completes Individual Event flow with validation, cancellation, responsive and accessibility proof", async ({
    page,
}) => {
    test.setTimeout(120_000);
    const consoleErrors: string[] = [];
    const serverErrors: string[] = [];
    page.on("console", (message) => {
        if (message.type() === "error") consoleErrors.push(message.text());
    });
    page.on("response", (response) => {
        if (response.status() >= 500)
            serverErrors.push(`${response.status()} ${response.url()}`);
    });
    await login(page);
    await createEvent(page, "Individual Flagship E2E", "Individual");
    await page.screenshot({
        path: `${evidenceDir}/03-draft-event-detail.png`,
        fullPage: true,
    });

    await page
        .getByRole("button", { name: "Konfirmasi dan jadwalkan" })
        .click();
    await expect(page.getByRole("alert")).toContainText(
        "minimal satu Challenge",
    );
    await page
        .getByLabel("Pilih Challenge")
        .selectOption(String(fixture.challengeId));
    await page.getByRole("button", { name: "Tambah Challenge" }).click();
    await expect(
        page.getByRole("heading", {
            name: "CTF Authoritative E2E",
            exact: true,
        }),
    ).toBeVisible();
    await page.screenshot({
        path: `${evidenceDir}/04-challenge-management.png`,
        fullPage: true,
    });
    await page
        .getByLabel("Pilih learner")
        .selectOption({ label: `CTF E2E Learner — ${fixture.learnerEmail}` });
    await page.getByRole("button", { name: "Tambah Participant" }).click();
    await expect(page.getByText("ctf-learner@e2e.local")).toBeVisible();
    await page.screenshot({
        path: `${evidenceDir}/05-participant-roster.png`,
        fullPage: true,
    });
    await page
        .getByRole("button", { name: "Konfirmasi dan jadwalkan" })
        .click();
    await expect(page.getByText("Terjadwal", { exact: true })).toBeVisible();
    await expect(
        page.getByRole("heading", { name: "Leaderboard" }),
    ).toBeVisible();
    await expect(
        page.getByRole("cell", { name: "0", exact: true }).first(),
    ).toBeVisible();
    await page.screenshot({
        path: `${evidenceDir}/07-scheduled-individual.png`,
        fullPage: true,
    });
    await page.screenshot({
        path: `${evidenceDir}/09-individual-leaderboard.png`,
        fullPage: true,
    });

    for (const width of [390, 768, 1440]) {
        await page.setViewportSize({ width, height: 1000 });
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= window.innerWidth,
            ),
        ).toBe(true);
    }
    await page.emulateMedia({ reducedMotion: "reduce" });
    for (const theme of ["light", "dark"]) {
        await page.evaluate(
            (value) =>
                document.documentElement.setAttribute("data-theme", value),
            theme,
        );
        const axe = await new AxeBuilder({ page })
            .include("main")
            .withTags(["wcag2a", "wcag2aa"])
            .analyze();
        expect(
            axe.violations.filter((item) =>
                ["serious", "critical"].includes(item.impact ?? ""),
            ),
        ).toEqual([]);
    }

    await page
        .getByLabel("Alasan pembatalan")
        .fill("Latihan dibatalkan oleh pengelola.");
    await page.getByRole("button", { name: "Batalkan Event" }).click();
    await expect(page.getByText("Dibatalkan", { exact: true })).toBeVisible();
    await expect(page.getByText(/Latihan dibatalkan/)).toBeVisible();
    expect(consoleErrors).toEqual([]);
    expect(serverErrors).toEqual([]);
});

test("Tenant Admin completes Team Event composition and sees zero-score Team leaderboard", async ({
    page,
}) => {
    test.setTimeout(120_000);
    await login(page);
    await createEvent(page, "Team Flagship E2E", "Team");
    await page
        .getByLabel("Pilih Challenge")
        .selectOption(String(fixture.challengeId));
    await page.getByRole("button", { name: "Tambah Challenge" }).click();
    await page.getByPlaceholder("Nama Team").fill("Blue Team");
    await page.getByRole("button", { name: "Buat Team" }).click();
    await expect(
        page.getByRole("heading", { name: "Blue Team", exact: true }),
    ).toBeVisible();
    await page.getByPlaceholder("Nama Team").fill("Gold Team");
    await page.getByRole("button", { name: "Buat Team" }).click();
    await expect(
        page.getByRole("heading", { name: "Gold Team", exact: true }),
    ).toBeVisible();
    await page
        .getByLabel("Pilih learner")
        .selectOption({ label: `CTF E2E Learner — ${fixture.learnerEmail}` });
    await page.getByRole("button", { name: "Tambah Participant" }).click();
    await expect(page.getByText(String(fixture.learnerEmail))).toBeVisible();
    await page
        .getByLabel("Pilih learner")
        .selectOption({
            label: `CTF E2E Second Learner — ${fixture.secondLearnerEmail}`,
        });
    await page.getByRole("button", { name: "Tambah Participant" }).click();
    await expect(
        page.getByText(String(fixture.secondLearnerEmail)),
    ).toBeVisible();
    await page
        .getByLabel("Team untuk CTF E2E Learner")
        .selectOption({ label: "Blue Team" });
    await expect(
        page
            .locator("article")
            .filter({
                has: page.getByRole("heading", {
                    name: "Blue Team",
                    exact: true,
                }),
            }),
    ).toContainText("CTF E2E Learner");
    await page
        .getByLabel("Team untuk CTF E2E Second Learner")
        .selectOption({ label: "Gold Team" });
    await expect(
        page
            .locator("article")
            .filter({
                has: page.getByRole("heading", {
                    name: "Gold Team",
                    exact: true,
                }),
            }),
    ).toContainText("CTF E2E Second Learner");
    await page.screenshot({
        path: `${evidenceDir}/06-team-management.png`,
        fullPage: true,
    });
    await page
        .getByRole("button", { name: "Konfirmasi dan jadwalkan" })
        .click();
    await expect(page.getByText("Terjadwal", { exact: true })).toBeVisible();
    await expect(page.getByRole("cell", { name: "Blue Team" })).toBeVisible();
    await expect(page.getByRole("cell", { name: "Gold Team" })).toBeVisible();
    await page.screenshot({
        path: `${evidenceDir}/08-scheduled-team.png`,
        fullPage: true,
    });
    await page.screenshot({
        path: `${evidenceDir}/10-team-leaderboard.png`,
        fullPage: true,
    });
});
