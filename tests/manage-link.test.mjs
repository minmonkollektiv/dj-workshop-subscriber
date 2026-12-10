import assert from 'node:assert/strict';
import { redeemManagementLink } from '../assets/manage-link.mjs';

async function run({ hash, response }) {
  const calls = [];
  const redirects = [];
  const historyCalls = [];
  const location = {
    href: `https://workshop.example.test/app/manage.php${hash}`,
    pathname: '/app/manage.php',
    search: '?from=email',
  };
  const didRedeem = redeemManagementLink({
    ...location,
    hash,
    history: { replaceState: (...args) => historyCalls.push(args) },
    fetch: async (url, options) => {
      calls.push({ url, options });
      return response;
    },
    replace: (url) => redirects.push(url),
  });
  await new Promise((resolve) => setTimeout(resolve, 0));
  return { calls, redirects, historyCalls, didRedeem };
}

const noToken = await run({ hash: '', response: null });
assert.equal(noToken.didRedeem, false, 'page without a management token does not redeem');
assert.equal(noToken.calls.length, 0, 'page without a management token makes no request');

const success = await run({
  hash: '#manage=abc_DEF-123',
  response: { ok: true, json: async () => ({ ok: true }) },
});
assert.equal(success.calls.length, 1, 'magic link is redeemed once');
assert.equal(success.calls[0].url, '/app/index.php', 'redeem request targets the app endpoint relative to its install path');
assert.equal(success.calls[0].options.method, 'POST', 'token is sent via POST');
assert.match(success.calls[0].options.body, /token=abc_DEF-123/, 'token is sent in the request body');
assert.equal(success.historyCalls[0][2], '/app/manage.php?from=email', 'token fragment is removed before redeeming');
assert.deepEqual(success.redirects, ['/app/manage.php'], 'successful redeem opens the dedicated management page');

const rejected = await run({
  hash: '#manage=bad-token',
  response: { ok: false, json: async () => ({ ok: false }) },
});
assert.deepEqual(rejected.redirects, ['/app/manage.php?invalid=1'], 'rejected token opens the management page with an error state');

const negativeJson = await run({
  hash: '#manage=bad-token',
  response: { ok: true, json: async () => ({ ok: false }) },
});
assert.deepEqual(negativeJson.redirects, ['/app/manage.php?invalid=1'], 'negative JSON response is treated as a failed redeem');

console.log('Magic-link tests passed.');
