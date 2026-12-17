import { module, test } from 'qunit';
import { setupTest, NotificationsStub } from 'dummy/tests/helpers';
import Service from '@ember/service';
import { settled } from '@ember/test-helpers';
import { taskbarState, resetTaskbarState } from '@fleetbase/ember-ui/utils/taskbar';

class PanelStub extends Service {
    opened = [];
    openById(id) {
        this.opened.push(id);
    }
}

// The taskbar writes in the run loop's actions queue.
const jobsOf = async () => {
    await settled();
    return Object.values(taskbarState.jobsById ?? {});
};
const ledger = { id: 'ext_ledger', public_id: 'ext_ledger', name: 'Ledger' };
const vroom = { id: 'ext_vroom', public_id: 'ext_vroom', name: 'VROOM Route Optimizer', icon_url: 'https://cdn.test/vroom.png' };

module('Unit | Service | install-jobs', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        resetTaskbarState();
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:extension-panel', PanelStub);
        this.jobs = this.owner.lookup('service:install-jobs');
        this.jobs.reload = () => this.reloads++;
        this.reloads = 0;
    });

    hooks.afterEach(function () {
        resetTaskbarState();
    });

    test('every job is in the taskbar group, with its steps while it runs, and leaves it when dismissed', async function (assert) {
        this.jobs.set(ledger.id, { id: ledger.id, action: 'update', name: 'Ledger', extension: ledger, status: 'running', phase: 'download', percent: 34 });
        const [job] = await jobsOf();
        assert.strictEqual(job.group, 'Extension jobs');
        assert.strictEqual(job.status, 'running');
        assert.strictEqual(job.progress, 34);
        assert.deepEqual(
            job.steps.map((step) => step.state),
            ['done', 'current', 'todo', 'todo']
        );
        assert.strictEqual(job.icon.letter, 'L', 'a monogram without an icon');

        job.onSelect();
        assert.deepEqual(this.owner.lookup('service:extension-panel').opened, ['ext_ledger'], 'the job opens its extension');

        this.jobs.dismiss(ledger);
        assert.deepEqual(await jobsOf(), []);
    });

    test('a failed job offers Try again, Details and Dismiss; a done one Reload now and Later', async function (assert) {
        this.jobs.set(vroom.id, { id: vroom.id, action: 'install', name: vroom.name, extension: vroom, status: 'failed', failure: { summary: 'Failed while: rebuilding the console.' } });
        let [job] = await jobsOf();
        assert.strictEqual(job.status, 'failed');
        assert.strictEqual(job.detail, 'Failed while: rebuilding the console.');
        assert.deepEqual(job.icon, { url: 'https://cdn.test/vroom.png' });
        assert.deepEqual(
            job.actions.map((item) => item.kind ?? 'default'),
            ['default', 'ghost', 'ghost']
        );
        job.actions[2].onClick();
        assert.deepEqual(await jobsOf(), [], 'Dismiss');

        this.jobs.set(vroom.id, { id: vroom.id, action: 'update', name: vroom.name, extension: vroom, status: 'done', reloadPending: true });
        [job] = await jobsOf();
        assert.strictEqual(job.status, 'done');
        assert.strictEqual(job.actions.length, 2);
        job.actions[0].onClick();
        assert.strictEqual(this.reloads, 1, 'Reload now');

        this.jobs.later(vroom.id);
        [job] = await jobsOf();
        assert.false(this.jobs.jobs[vroom.id].reloadPending);
        assert.strictEqual(job.actions.length, 1, 'Later leaves Reload now');
    });

    test('Update selected runs one job after another, the rest waiting their turn', async function (assert) {
        const started = [];
        let finish;
        this.jobs.start = (action, extension) => {
            started.push(extension.id);
            this.jobs.set(extension.id, { status: 'running', phase: 'prepare', percent: 0 });
            return new Promise((resolve) => {
                finish = () => {
                    this.jobs.set(extension.id, { status: 'done', percent: 100 });
                    resolve(extension.id);
                };
            });
        };

        const queue = this.jobs.startQueue('update', [ledger, vroom, null]);
        await Promise.resolve();
        assert.deepEqual(started, ['ext_ledger'], 'one at a time');
        const waiting = (await jobsOf()).find((job) => job.detail?.startsWith('Waiting'));
        assert.strictEqual(waiting.detail, 'Waiting for 1 other installation to finish…');
        assert.strictEqual(waiting.progress, null);

        finish();
        await new Promise((resolve) => setTimeout(resolve, 0));
        assert.deepEqual(started, ['ext_ledger', 'ext_vroom']);
        finish();
        assert.deepEqual(await queue, ['ext_ledger', 'ext_vroom']);
    });

    test('a queued job dismissed while it waits is skipped, and one that cannot start leaves the list', async function (assert) {
        const started = [];
        this.jobs.start = async (action, extension) => {
            started.push(extension.id);
            return null; // refused: it never ran
        };
        this.jobs.set(ledger.id, { id: ledger.id, status: 'running' });

        const results = await this.jobs.startQueue('update', [ledger, vroom]);
        assert.deepEqual(started, ['ext_vroom'], 'a job already running is not queued again');
        assert.deepEqual(results, [null]);
        assert.strictEqual(this.jobs.jobs[vroom.id], undefined, 'refused: gone from the list');

        let finish;
        this.jobs.start = (action, extension) => {
            started.push(extension.id);
            return new Promise((resolve) => (finish = resolve));
        };
        this.jobs.dismiss(ledger);
        const queue = this.jobs.startQueue('install', [ledger, vroom]);
        this.jobs.dismiss(vroom);
        finish('done');
        assert.deepEqual(await queue, ['done']);
        assert.deepEqual(started, ['ext_vroom', 'ext_ledger'], 'dismissed before its turn');
        assert.deepEqual(await this.jobs.startQueue('install'), []);
    });
});
