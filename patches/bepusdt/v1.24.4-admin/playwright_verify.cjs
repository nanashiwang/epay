// Run against the gateway's built web/dist directory. No server or credentials needed.
"use strict";
const fs = require("node:fs");
const path = require("node:path");
const { parseArgs } = require("node:util");
const { chromium } = require("playwright");

const { values: args } = parseArgs({ options: {
  dist: { type: "string" }, "out-dir": { type: "string" }, label: { type: "string", default: "run" }
} });
if (!args.dist || !args["out-dir"] || !/^[A-Za-z0-9_-]+$/.test(args.label)) {
  throw new Error("Usage: node playwright_verify.cjs --dist <web/dist> --out-dir <dir> [--label name]");
}

const out = path.resolve(args["out-dir"]);
const assets = fs.realpathSync(path.join(args.dist, "assets"));
const html = fs.readFileSync(path.join(args.dist, "secure.html"), "utf8");
const entry = html.match(/<script\b[^>]*\btype=["']module["'][^>]*\bsrc=["']([^"']+)["']/i)?.[1];
if (!entry?.startsWith("/secure/assets/")) throw new Error("Expected a built /secure/assets/ entry module");
const origin = "https://admin.invalid";
const types = { ".css": "text/css", ".js": "text/javascript", ".svg": "image/svg+xml",
  ".ttf": "font/ttf", ".woff": "font/woff", ".woff2": "font/woff2", ".png": "image/png" };

async function verify(browser, name, width, height, mobile) {
  const context = await browser.newContext({
    viewport: { width, height }, isMobile: mobile, hasTouch: mobile, serviceWorkers: "block"
  });
  const page = await context.newPage();
  page.setDefaultTimeout(10000);
  const failures = [];
  const check = (ok, message) => { if (!ok) failures.push(name + ": " + message); };
  const screenshot = state => page.screenshot({
    path: path.join(out, [args.label, name, state].join("-") + ".png")
  });

  // Leave the parser and CSS running while the main module waits. Always release the gate.
  let resume;
  const gate = new Promise(resolve => { resume = resolve; });
  page.on("pageerror", err => failures.push(name + ": " + err.name));
  page.on("console", msg => check(msg.type() !== "error", "console error"));
  await context.route("**/*", async route => {
    const req = route.request();
    const url = new URL(req.url());
    if (req.method() !== "GET" || url.origin !== origin) {
      failures.push(name + ": unexpected external or non-GET request");
      return route.abort();
    }
    const uri = url.pathname;
    if (uri === "/") return route.fulfill({ contentType: "text/html; charset=utf-8", body: html });
    if (uri.startsWith("/secure/assets/")) {
      const file = path.resolve(assets, uri.slice("/secure/assets/".length));
      if (file.startsWith(assets + path.sep) && fs.existsSync(file) && fs.statSync(file).isFile()
          && fs.realpathSync(file).startsWith(assets + path.sep)) {
        if (uri === entry) await gate;
        return route.fulfill({ path: file, contentType: types[path.extname(file)] });
      }
    }
    failures.push(name + ": 404 " + uri);
    return route.fulfill({ status: 404, body: "not found" });
  });

  try {
    const pending = page.waitForRequest(origin + entry);
    await Promise.all([pending, page.goto(origin, { waitUntil: "commit" })]);
    await page.waitForFunction(() => document.querySelector("#app > div") &&
      [...document.styleSheets].some(sheet => sheet.href?.includes("/secure/assets/css/")));
    await screenshot("loading");
    const loading = await page.evaluate(() => {
      const el = document.querySelector("#app > .loading-page > .dc-loader");
      if (!el) return null;
      const box = el.getBoundingClientRect();
      const css = getComputedStyle(el);
      return {
        width: box.width, height: box.height,
        dx: box.left + box.width / 2 - innerWidth / 2, dy: box.top + box.height / 2 - innerHeight / 2,
        unique: [".loading-page", ".dc-loader"].every(sel => document.querySelectorAll(sel).length === 1),
        visible: css.display !== "none" && css.visibility === "visible" && Number(css.opacity) === 1,
        painted: css.backgroundImage.includes("linear-gradient") && css.backgroundImage.includes("rgb(22, 93, 255)"),
        animated: css.animationName === "l1" && el.getAnimations().some(a => a.playState === "running"),
        fits: document.documentElement.scrollWidth <= innerWidth
      };
    });
    check(!await page.locator(".init-page, .snow-loader").count(), "legacy loader still present");
    check(loading?.unique && loading.visible && loading.painted && loading.animated, "missing or inactive loader");
    check(loading?.fits && Math.abs(loading.dx) <= 1 && Math.abs(loading.dy) <= 1
      && Math.abs(loading.width - 45) <= 0.5 && Math.abs(loading.height - 45) <= 0.5, "loader size or alignment");
    resume();

    const title = page.locator(".login_box .login_title");
    await title.waitFor({ state: "visible" });
    await page.locator("#app[data-v-app] input").first().waitFor({ state: "visible" });
    await screenshot("mounted");
    check(new URL(page.url()).hash === "#/login" && (await title.innerText()).trim() === "Welcome Back", "login route");
    check(await page.locator(".banner_box").count() === (mobile ? 0 : 1), "login banner layout");
    check(!await page.locator(".loading-page, .dc-loader, .init-page, .snow-loader").count(), "stale loader");
    return { name, width, height, loading, failures };
  } finally {
    resume();
    await context.close();
  }
}

async function run() {
  fs.mkdirSync(out, { recursive: true });
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH });
  try {
    const results = [];
    for (const params of [["desktop", 1280, 800, false], ["mobile", 390, 844, true], ["narrow", 320, 640, true]]) {
      const result = await verify(browser, ...params);
      console.log(result.name, result.failures.join(", ") || "PASS");
      results.push(result);
    }
    const failures = results.flatMap(r => r.failures);
    const report = { passed: failures.length === 0, failures, results };
    fs.writeFileSync(path.join(out, args.label + "-playwright-report.json"), JSON.stringify(report, null, 2) + "\n");
    if (failures.length) process.exitCode = 1;
  } finally {
    await browser.close();
  }
}
run().catch(error => { console.error(error.message); process.exitCode = 2; });
