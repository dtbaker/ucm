import { execSync } from 'child_process';
import { test, expect } from '@playwright/test';
import { login } from './seed';
import { DIAGNOSTIC } from './diagnostics';

/**
 * Pages that used to print request or record text into the page unescaped.
 *
 * Each one is loaded with a value that would break out of where it lands - an attribute, a
 * JavaScript string - and has to come back as that text and nothing else: no page error from a
 * script that stopped parsing, no element the text managed to open, no PHP diagnostic.
 */

const HOSTILE = '"><b id="injected">x</b>\'</script>';

/** The options the note form is opened with, as the app itself serialises them. */
function noteOptions(): string {
  const payload = { owner_table: 'customer', owner_id: 1, title: 'Customers', view_link: `/?m=customer&a=${HOSTILE}` };
  return execSync(`php -r 'echo base64_encode(serialize(json_decode($argv[1], true)));' -- ${JSON.stringify(JSON.stringify(payload))}`, { encoding: 'utf8' });
}

test.describe('Escaped output', () => {
  test('the note form keeps a hostile link inside its hidden field', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    await login(page);
    await page.goto(`/?m[]=note&p[]=note_admin&note_id=new&display_mode=ajax&options=${encodeURIComponent(noteOptions())}`);

    expect(await page.locator('#injected').count(), 'the text must not become an element').toBe(0);
    expect(await page.locator('#form_rel_data').inputValue(), 'and must come back as it went in').toBe(`/?m=customer&a=${HOSTILE}`);
    expect(await page.content()).not.toMatch(DIAGNOSTIC);
    expect(errors).toEqual([]);
  });

  test('the encryption popup parses, with its keys written as script strings', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    await login(page);
    await page.goto('/?m[]=encrypt&p[]=encrypt_popup&encrypt_field_name=escaped_pages_spec&page_name=escaped_pages_spec_page&callback_id=x&editable=1');

    expect(await page.evaluate(() => typeof (window as any).do_crypt)).toBe('function');
    expect(await page.evaluate(() => (window as any).rsa2.e)).toBe('010001');
    expect(await page.content()).not.toMatch(DIAGNOSTIC);
    expect(errors).toEqual([]);
  });

  test('the data field screens parse and print no diagnostic', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    await login(page);
    for (const url of [
      '/?m[]=data&p[]=admin_data_open&data_type_id=3&data_record_id=new',
      '/?m[]=data&p[]=admin_data_open&data_type_id=3&data_record_id=1',
      '/?m[]=data&p[]=data_type_admin_group_open&data_type_id=3&data_field_group_id=10',
    ]) {
      await page.goto(url);
      expect(await page.content(), url).not.toMatch(DIAGNOSTIC);
    }
    expect(errors).toEqual([]);
  });
});
