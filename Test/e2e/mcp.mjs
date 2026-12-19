// The Tally tools against its page and the review task. Started by mcp.sh.
import assert from 'node:assert/strict';
import {call, checkTools, denied, seed, web} from './mcp-client.mjs';

const read = (as, args) => call(as, 'tally_read', 'list', args);
const write = (as, action, args) => call(as, 'tally_write', action, args);
const club = {name: 'Paper & ink club', amount: '12.99', currency: 'USD', cycle: 'monthly', renewal: '2032-01-31', notice: 7};
await checkTools('tally', 'add', club);

const {item} = await write('member', 'add', {...club, request_key: 'club'});
const cost_id = item.id;
assert.deepEqual(item, {id: cost_id, ...club, deadline: '2032-01-24', review_day: '2032-01-23', cancelled: false,
    review_requested: false, task_id: null, can_undo_keep: false, revision: 1});
assert.deepEqual((await write('member', 'add', {...club, request_key: 'club'})).item, item);
const list = await read('reader');
assert.deepEqual([list.account, list.totals, list.items], ['member', {USD: {monthly: '12.99', yearly: '155.88'}}, [item]]);
const kept = await write('member', 'keep', {cost_id, revision: 1});
assert.deepEqual([kept.item.renewal, kept.item.can_undo_keep], ['2032-02-29', true]);
assert.deepEqual(await write('member', 'keep', {cost_id, revision: 1}), kept);
assert.equal((await write('member', 'undo_keep', {cost_id, revision: 2})).item.renewal, '2032-01-31');
assert.equal((await write('member', 'update', {cost_id, revision: 3, amount: '20'})).item.amount, '20.00');
assert.match((await write('member', 'update', {cost_id, revision: 3, amount: '30'})).error, /changed since/);
console.log('PASS add once, list with totals, keep once, undo, update, refuse a stale change');

const open = await web('member');
const page = () => open({controller: 'TallyController', action: 'index', plugin: 'Tally'});
const shown = await page();
for (const text of [club.name, '20.00', '240.00']) assert.ok(shown.includes(text), text);
const {item: {task_id}} = await write('member', 'create_review', {cost_id, revision: 4, project_id: seed.project});
const task = await open({controller: 'TaskViewController', action: 'show', project_id: seed.project, task_id});
assert.ok(task.includes('Review a renewal in Tally') && !task.includes(club.name));
assert.match((await write('member', 'create_review', {cost_id, revision: 5, project_id: seed.project})).error, /already requested/);
assert.match((await write('member', 'create_review', {cost_id, revision: 5, project_id: 99999})).error, /^project_id: /);
assert.equal((await write('member', 'cancel', {cost_id, revision: 5})).item.cancelled, true);
assert.deepEqual([(await read('reader')).items.length, (await read('reader', {status: 'cancelled'})).items.length], [0, 1]);
assert.equal((await write('member', 'restore', {cost_id, revision: 6})).item.cancelled, false);
console.log('PASS the page shows the same, one review task without the name, cancel and restore');

const own = (await write('viewer', 'add', club)).item;
assert.match((await write('viewer', 'create_review', {cost_id: own.id, revision: 1, project_id: seed.project})).error, /^project_id: /);
for (const as of ['stranger', 'boss']) {
    assert.deepEqual((await read(as, {status: 'all'})).items, []);
    for (const action of ['update', 'keep', 'undo_keep', 'cancel', 'restore']) assert.deepEqual(await write(as, action, {cost_id, revision: 7}), denied, as + ' ' + action);
    assert.deepEqual(await write(as, 'create_review', {cost_id, revision: 7, project_id: seed.project}), denied);
}
for (const args of [{amount: '9,99'}, {amount: '900.50', currency: 'JPY'}, {renewal: '2032-02-30'}]) {
    assert.match((await write('member', 'add', {...club, ...args})).error, /^Check the values/, JSON.stringify(args));
}
assert.equal((await read('member')).items.length, 1);
console.log('PASS a viewer gets no review task, a stranger and an app admin are denied, bad values are refused');
