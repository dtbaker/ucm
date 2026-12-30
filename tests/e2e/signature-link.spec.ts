import { test, expect, Page } from '@playwright/test';
import { aCustomer, createRecord, deleteRecord, login } from './seed';
import { expectNoWrites, loginWith } from './restricted';
import { idsMatching } from './db';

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
 *   - a session is not enough on its own: the popup then takes the job and task from the
 *     request, so the signed-in user must be allowed to see that job. A login with no job
 *     permission, or one limited to the jobs it is assigned to, is refused for any other.
 */

const REFUSED = 'Bad link, try again';
const PAST_THE_GATE = 'Incorrect link, please report this issue.';

/** The popup link the header script hands a signed-in user, split into the parts ext.php takes. */
async function popupLink(page: Page, signIn = true): Promise<{ i: string; hash: string }> {
  if (signIn) {
    await login(page);
  }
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

  test.describe('for a signed-in user who may not see the job', () => {
    let admin: Page;
    let customerId: string;
    let jobId: string;
    let taskId: string;
    let nobody: Awaited<ReturnType<typeof loginWith>>;
    let assignedOnly: Awaited<ReturnType<typeof loginWith>>;
    let customerContact: Awaited<ReturnType<typeof loginWith>>;

    test.beforeAll(async ({ browser }) => {
      admin = await browser.newPage();
      await login(admin);
      customerId = await aCustomer(admin);
      jobId = await createRecord(admin, '/?m[]=job', {
        _process: 'save_job', job_id: 'new', name: 'Signature Access Job ' + Date.now(), customer_id: customerId, _redirect: '',
      }, 'job_id');
      await admin.goto('/?m[]=job&p[]=job_admin&job_id=' + jobId);
      await admin.goto('/?m[]=customer&p[]=customer_admin');
      const token = String(await admin.evaluate(() => (window as any).ucm.form_auth_key));
      await admin.request.post('/?m[]=job', {
        form: {
          _process: 'save_job_tasks_ajax', job_id: jobId,
          'job_task[new][description]': 'Signature Access Task', 'job_task[new][hours]': '1', form_auth_key: token,
        },
        failOnStatusCode: false,
      });
      [taskId] = await idsMatching({ table: 'task', column: 'description', like: 'Signature Access Task' }, 'task_id', 1);
      expect(taskId, 'the task was not created').toBeTruthy();

      nobody = await loginWith(admin, browser, 'Signature none');
      assignedOnly = await loginWith(admin, browser, 'Signature assigned', [
        { category: 'Job', name: 'Jobs', actions: ['view'] },
        { category: 'Job', name: 'Job Tasks', actions: ['view'] },
        { category: 'Customer', name: 'Customers', actions: ['view'] },
      ], ['Only jobs I am assigned to']);
      // What a customer's own login looks like: jobs of its customers only, and it is a contact of none of ours.
      customerContact = await loginWith(admin, browser, 'Signature customer', [
        { category: 'Job', name: 'Jobs', actions: ['view'] },
        { category: 'Customer', name: 'Customers', actions: ['view'] },
      ], ['Jobs from customers I have access to', 'Only customer I am assigned to as a contact']);
    });

    test.afterAll(async () => {
      await nobody?.cleanup();
      await assignedOnly?.cleanup();
      await customerContact?.cleanup();
      if (jobId) {
        await deleteRecord(admin, '/?m[]=job', 'save_job', 'job_id', jobId);
      }
      await admin?.close();
    });

    const popup = (link: { i: string; hash: string }) =>
      `/ext.php?m=signature&h=signature_job_task&i=${encodeURIComponent(link.i)}&hash=${link.hash}&job_id=${jobId}&task_id=${taskId}`;

    test('the administrator reaches the sign-off page for the job', async () => {
      const body = await (await admin.request.get(popup(await popupLink(admin, false)))).text();
      expect(body).toContain('Approval for Task');
      expect(body).toContain('Signature Access Task');
    });

    for (const who of ['nobody', 'assignedOnly', 'customerContact'] as const) {
      test(`${who} is refused the page and cannot sign`, async () => {
        const r = { nobody, assignedOnly, customerContact }[who];
        const link = await popupLink(r.visitor, false);

        const body = await (await r.visitor.request.get(popup(link))).text();
        expect(body).not.toContain('Approval for Task');
        expect(body).not.toContain('Signature Access Task');
        expect(body).toContain(PAST_THE_GATE);

        await expectNoWrites(['signature', 'signature_job_task'], async () => {
          const saved = await r.visitor.request.post(popup(link), {
            form: {
              save_signature: '1', job_id: jobId, task_id: taskId, name: 'Not Allowed',
              output: '[{"lx":1,"ly":1,"mx":2,"my":2}]', form_auth_key: await r.token(),
            },
            failOnStatusCode: false,
          });
          expect(await saved.text()).not.toContain('Signature saved');
        }, 'a signature saved by a login that cannot see the job');
      });
    }
  });
});
