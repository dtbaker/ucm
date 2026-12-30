import { test, expect } from '@playwright/test';
import { login } from './seed';

/**
 * The public signature endpoint only answers links this installation signed.
 *
 * ext.php?m=signature&h=signature_job_task has no login in front of it - a customer signs
 * from a link. Every other public hook checks a hash made with the installation secret
 * before it does anything; this one used to read job_id and task_id straight from the
 * request and render the sign-off page for whatever job a stranger named. Reported
 * privately by Peter Wilfahrt (https://github.com/p-w).
 *
 * The one signed link that exists is the popup's, which the header script prints for
 * logged-in users only: it signs an empty argument list, and the popup then supplies the
 * job and task itself. So the rules are:
 *   - no hash, a wrong hash, or arguments that do not match the hash: refused
 *   - the signed popup link without a session: refused, whatever job it names
 *   - the signed popup link with a session: gets past both checks (and then fails to find
 *     a job that does not exist, which is the proof it got that far)
 */

const REFUSED = 'Bad link, try again';
const PAST_THE_GATE = 'Incorrect link, please report this issue.';

/** The popup link the header script hands a signed-in user, split into the parts ext.php takes. */
async function popupLink(page: import('@playwright/test').Page): Promise<{ i: string; hash: string }> {
  await login(page);
  await page.goto('/');
  const html = await page.content();
  const found = html.match(/ucm\.signature\.ajax_url = '([^']+)'/);
  expect(found, 'the signature plugin prints its popup link in the header for signed-in users').not.toBeNull();
  const url = (found as RegExpMatchArray)[1].replace(/&amp;/g, '&');
  const path = url.match(/m\.signature\/h\.signature_job_task\/i\.([^/]*)\/hash\.([0-9a-f]+)/);
  expect(path, 'the popup link has the signed form external/m.signature/h.signature_job_task/i.../hash...').not.toBeNull();

  return { i: decodeURIComponent((path as RegExpMatchArray)[1]), hash: (path as RegExpMatchArray)[2] };
}

const job = (extra = '') => `&job_id=999999&task_id=1${extra}`;
const encoded = (args: object) => Buffer.from(JSON.stringify(args)).toString('base64');

test.describe('Public signature link', () => {
  test('is refused without a valid hash, and for a stranger even with the signed popup link', async ({ page, browser }) => {
    const { i, hash } = await popupLink(page);

    // A context of its own: no session cookie anywhere near these.
    const stranger = await browser.newContext();
    const get = async (query: string) => (await stranger.request.get('/ext.php?m=signature&h=signature_job_task' + query)).text();

    // The original hole: ids in the request, nothing else.
    expect(await get(job())).toContain(REFUSED);
    // ids in the arguments, with no hash.
    expect(await get(`&i=${encodeURIComponent(encoded({ job_id: 999999, task_id: 1 }))}`)).toContain(REFUSED);
    // ids in the arguments, with a hash that is not for them.
    expect(await get(`&i=${encodeURIComponent(encoded({ job_id: 999999, task_id: 1 }))}&hash=${hash}`)).toContain(REFUSED);
    // a hash that is just wrong, and one that is the wrong type.
    expect(await get(`&i=${encodeURIComponent(i)}&hash=0123456789abcdef` + job())).toContain(REFUSED);
    expect(await get(`&i=${encodeURIComponent(i)}&hash[]=${hash}` + job())).toContain(REFUSED);
    // arguments that are not an array at all.
    expect(await get(`&i=${encodeURIComponent(Buffer.from('"x"').toString('base64'))}&hash=${hash}`)).toContain(REFUSED);
    // the genuine popup link, but nobody is signed in: ids from the request are for staff only.
    expect(await get(`&i=${encodeURIComponent(i)}&hash=${hash}` + job())).toContain(REFUSED);

    await stranger.close();
  });

  test('still works for the signed-in user the popup was made for', async ({ page }) => {
    const { i, hash } = await popupLink(page);

    const body = await (await page.request.get(`/ext.php?m=signature&h=signature_job_task&i=${encodeURIComponent(i)}&hash=${hash}` + job())).text();

    // Past the hash and the session checks; this job does not exist, so the page says so.
    expect(body).not.toContain(REFUSED);
    expect(body).toContain(PAST_THE_GATE);
  });
});
