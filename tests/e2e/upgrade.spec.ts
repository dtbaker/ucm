import { execSync } from 'child_process';
import { test, expect, Page, APIRequestContext } from '@playwright/test';
import { login, formAuthKey } from './seed';

/**
 * The client half of updating, driven over HTTP against a stand-in for the update server
 * (tests/e2e/fixtures/update-server.php). Its one offer is the `config` plugin read from this
 * working copy, so a successful update writes every file back byte for byte - which the git
 * check at the end relies on: a working copy that is still clean afterwards is the proof that
 * the bytes that arrived are the bytes that were sent.
 *
 * The real server lives in the website repository, which tests it. tests/unit/UpgradeClientTest.php
 * covers the client's decisions - checksums, path safety - with no network in the way; this covers
 * the leg that one cannot: the client POSTing to a running server and writing what comes back.
 * The `config` plugin is the one updated here deliberately: it is the plugin this code lives in,
 * so nothing outside this scope is touched even if something goes wrong.
 */

const SETTINGS_URL = '/?m[]=config&p[]=config_settings&_process=save_config';
const UPGRADE_URL = '/?m[]=config&p[]=config_upgrade';
const SERVER_URL = 'http://localhost/tests/e2e/fixtures/update-server.php';
const SCOPE = 'includes/plugin_config';

/** Purchase codes the test wrapper (tests/e2e/fixtures/update-server.php) knows. */
const LICENCE = '00000000-e2e0-4000-8000-000000000001';
const OTHER_ITEM = '00000000-e2e0-4000-8000-000000000002';
const PHP_TOO_OLD = '00000000-e2e0-4000-8000-000000000003';

/** Settings this spec changes, and what they were before it started. */
const CHANGED = ['ucm_upgrade_url', '_installation_code'] as const;
const originals: Record<string, string> = {};

/**
 * The advanced settings page lays out a few thousand rows, so it is loaded once and every
 * value this spec needs is read out of that one render.
 */
async function openSettings(page: Page): Promise<string> {
  await page.goto('/?m[]=config&p[]=config_settings');
  const key = await page.evaluate(() => (window as any).ucm?.form_auth_key);
  expect(key, 'the settings page should publish a form auth key').toBeTruthy();
  return key;
}

async function readSettings(page: Page, names: readonly string[]): Promise<Record<string, string>> {
  return page.evaluate((wanted) => {
    const out: Record<string, string> = {};
    for (const name of wanted) {
      const span = document.querySelector(`span.config_variable[data-name="config[${name}]"]`);
      out[name] = span ? (span.textContent ?? '').trim() : '';
    }
    return out;
  }, names as string[]);
}

async function saveSettings(page: Page, key: string, values: Record<string, string>) {
  const form: Record<string, string> = { _process: 'save_config', form_auth_key: key };
  for (const [name, value] of Object.entries(values)) {
    form[`config[${name}]`] = value;
  }
  const response = await page.request.post(SETTINGS_URL, { form, maxRedirects: 0, failOnStatusCode: false });
  expect(response.status(), 'saving settings should redirect, not refuse').toBeLessThan(400);
}

function workingCopy(): string {
  return execSync(`git status --porcelain -- ${SCOPE}`, { encoding: 'utf8' });
}

async function postUpgrade(request: APIRequestContext, form: Record<string, string>) {
  const response = await request.post(UPGRADE_URL, { form, failOnStatusCode: false });
  return { status: response.status(), body: await response.text() };
}

test.describe.configure({ mode: 'serial' });

test.describe('Updating from an update server', () => {
  test.beforeAll(async ({ browser }) => {
    test.setTimeout(120000);
    const page = await browser.newPage();
    await login(page);
    const key = await openSettings(page);
    Object.assign(originals, await readSettings(page, CHANGED));
    await saveSettings(page, key, {
      ucm_upgrade_url: SERVER_URL,
      // The update server only answers a request that carries a purchase code it can verify.
      _installation_code: LICENCE,
    });
    await page.close();
  });

  test.afterAll(async ({ browser }) => {
    test.setTimeout(120000);
    const page = await browser.newPage();
    await login(page);
    const key = await openSettings(page);
    await saveSettings(page, key, {
      ucm_upgrade_url: originals.ucm_upgrade_url || 'https://api.ultimateclientmanager.com/upgrade.php',
      _installation_code: originals._installation_code || '',
    });
    await page.close();
  });

  test('an upgrade with no form auth key is refused', async ({ page }) => {
    await login(page);
    const before = workingCopy();

    const result = await postUpgrade(page.request, {
      install_upgrade: 'yes',
      via_ajax: 'yes',
      plugin_name: 'config',
    });

    expect(result.body).toContain('out of date');
    expect(result.body).not.toContain('installed</strong> successfully');
    expect(workingCopy(), 'a refused upgrade must not write anything').toBe(before);
  });

  test('an upgrade installs the files it is sent, unchanged', async ({ page }) => {
    await login(page);
    const before = workingCopy();
    const key = await formAuthKey(page);

    const result = await postUpgrade(page.request, {
      install_upgrade: 'yes',
      via_ajax: 'yes',
      plugin_name: 'config',
      form_auth_key: key,
    });

    expect(result.status).toBe(200);
    const data = JSON.parse(result.body);
    expect(data.errors, `the upgrade reported: ${data.message}`).toEqual([]);
    expect(data.success).toBe(1);
    expect(data.message).toContain('installed</strong> successfully');
    expect(data.message).not.toContain('REFUSED');

    // The server and the client are the same installation, so every file written is the
    // file that was already there. Anything else - a truncated write, a mangled encoding,
    // a path escaping the plugin - shows up here as a dirty working copy.
    expect(workingCopy(), 'the update wrote something different from what it was sent').toBe(before);
  });

  test('an install step the server refuses is not reported as a success', async ({ page }) => {
    // The Upgrade page checks the code before it offers anything, so the way to reach the install
    // step with a refused code is a code that was good at the check and revoked after it - or a
    // request made straight to the step, as here, with a code that is a sale of something else.
    await login(page);
    const key = await openSettings(page);
    await saveSettings(page, key, { _installation_code: OTHER_ITEM });
    try {
      const before = workingCopy();
      const result = await postUpgrade(page.request, {
        install_upgrade: 'yes',
        via_ajax: 'yes',
        plugin_name: 'config',
        form_auth_key: await formAuthKey(page),
      });

      expect(result.status).toBe(200);
      const data = JSON.parse(result.body);
      expect(data.success, `a refused download was reported as a success: ${data.message}`).toBeFalsy();
      expect(data.errors.length, 'the refusal should be listed as an error').toBeGreaterThan(0);
      expect(data.message).toContain('was not recognised');
      expect(data.message).not.toContain('installed</strong> successfully');
      expect(workingCopy(), 'a refused download must not write anything').toBe(before);
    } finally {
      await saveSettings(page, await openSettings(page), { _installation_code: LICENCE });
    }
  });

  test('a server that says the release needs a newer PHP is believed, and nothing is installed', async ({ page }) => {
    await login(page);
    const key = await openSettings(page);
    await saveSettings(page, key, { _installation_code: PHP_TOO_OLD });
    try {
      const before = workingCopy();
      const check = await page.request.post(UPGRADE_URL, {
        form: { check_upgrade: 'yes', form_auth_key: await formAuthKey(page) },
        failOnStatusCode: false,
      });
      const body = await check.text();
      expect(body).toContain('needs PHP 8.5 or newer');
      expect(body).not.toContain('Update to plugin');

      const result = await postUpgrade(page.request, {
        install_upgrade: 'yes',
        via_ajax: 'yes',
        plugin_name: 'config',
        form_auth_key: await formAuthKey(page),
      });
      const data = JSON.parse(result.body);
      expect(data.success).toBeFalsy();
      expect(data.message).toContain('needs PHP 8.5 or newer');
      expect(data.message).not.toContain('installed</strong> successfully');
      expect(workingCopy(), 'a refused release must not write anything').toBe(before);
    } finally {
      await saveSettings(page, await openSettings(page), { _installation_code: LICENCE });
    }
  });

  test('Run Manual Upgrades checks every plugin and says it all worked', async ({ page }) => {
    // The same function the demo's deployment runs from a shell (custom/demo/upgrade.php), so it
    // is covered here for both: every plugin is named, none fails, and the page ends in success.
    test.setTimeout(120000);
    await login(page);
    const key = await formAuthKey(page);
    const result = await postUpgrade(page.request, { run_upgrade: 'yes', form_auth_key: key });

    expect(result.status).toBe(200);
    expect(result.body).toContain('Checking plugin:');
    expect(result.body).toContain('Success! Everything worked.');
    expect(result.body).not.toContain('class="error_text">failed');
    expect(result.body).not.toMatch(/\b(Warning|Notice|Deprecated|Fatal error)<\/b>:/);
  });

  test('an installation already up to date is offered nothing', async ({ page }) => {
    // The server here is this same installation, so there is genuinely nothing to send.
    // An update mechanism that offers an update anyway is one that never stops nagging.
    await login(page);
    const key = await formAuthKey(page);
    const response = await page.request.post(UPGRADE_URL, {
      form: { check_upgrade: 'yes', form_auth_key: key },
      failOnStatusCode: false,
    });
    const body = await response.text();

    expect(response.status()).toBe(200);
    expect(body).toContain('No upgrade available at this time');
    expect(body).not.toContain('Incorrect API url');
    expect(body).not.toMatch(/\b(Warning|Notice|Deprecated|Fatal error)<\/b>:/);
  });
  test('without a licence code the Upgrade page asks for one and does not contact the update server', async ({ page }) => {
    test.setTimeout(120000);
    await login(page);
    const settingsKey = await openSettings(page);
    await saveSettings(page, settingsKey, { _installation_code: '' });
    try {
      const key = await formAuthKey(page);
      const response = await page.request.post(UPGRADE_URL, {
        form: { check_upgrade: 'yes', form_auth_key: key },
        failOnStatusCode: false,
      });
      const body = await response.text();
      expect(response.status()).toBe(200);
      expect(body).toContain('Automated updates need a licence code');
      expect(body).not.toContain('No upgrade available at this time');

      await page.goto(UPGRADE_URL);
      await expect(page.getByText('Please enter your license code below to receive automated updates').first()).toBeVisible();
      await expect(page.getByText('the address of this site are sent to the update server').first()).toBeVisible();
    } finally {
      const again = await openSettings(page);
      await saveSettings(page, again, { _installation_code: LICENCE });
    }
  });
});
