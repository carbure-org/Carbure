// Single sign-on (portal/modules/oidcLoginModule.js): reading ?oidc=ok / error / linked /
// link_error from the URL, exchanging the ticket cookie for the session (or the second
// factor first), translated error messages, link and unlink from the profile
import './setup.mjs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mockFetch } from './setup.mjs';
import { oidcResultOf, oidcErrorMessage, oidcClearedUrl, createOidcLoginModule } from '../../portal/modules/oidcLoginModule.js';

test('oidcResultOf: ok or error with its reason, null without ?oidc=', () => {
    assert.deepEqual(oidcResultOf('?oidc=ok'), { status: 'ok', reason: null });
    assert.deepEqual(oidcResultOf('?oidc=error&reason=locked'), { status: 'error', reason: 'locked' });
    assert.deepEqual(oidcResultOf('?oidc=linked'), { status: 'linked', reason: null });
    assert.deepEqual(oidcResultOf('?oidc=link_error&reason=already_linked'), { status: 'link_error', reason: 'already_linked' });
    assert.equal(oidcResultOf(''), null);
    assert.equal(oidcResultOf('?foo=bar'), null);
    assert.equal(oidcResultOf('?oidc=whatever'), null);
});

test('oidcErrorMessage: translated per reason, an unknown one falls back to the generic failure', () => {
    const t = key => key;
    assert.equal(oidcErrorMessage('denied', t), 'oidcErrorDenied');
    assert.equal(oidcErrorMessage('unknown_user', t), 'oidcErrorUnknownUser');
    assert.equal(oidcErrorMessage('already_linked', t), 'oidcErrorAlreadyLinked');
    assert.equal(oidcErrorMessage('locked', t), 'oidcErrorLocked');
    assert.equal(oidcErrorMessage('failed', t), 'oidcErrorFailed');
    assert.equal(oidcErrorMessage('something-else', t), 'oidcErrorFailed');
    assert.equal(oidcErrorMessage(null, t), 'oidcErrorFailed');
});

test('oidcClearedUrl: removes oidc and reason, keeps the rest', () => {
    assert.equal(oidcClearedUrl('https://carbure.example.com/portal/?oidc=ok&foo=bar'), 'https://carbure.example.com/portal/?foo=bar');
    assert.equal(oidcClearedUrl('https://carbure.example.com/portal/?oidc=error&reason=locked'), 'https://carbure.example.com/portal/');
});

/** `this` of the portal, with the oidc module mixed in */
function context(api = null) {
    const module = createOidcLoginModule(() => api);
    return {
        ...module.data(),
        ...module.methods,
        apiBaseUrl: 'https://carbure.example.com/api',
        loginError: null,
        loginForm: { username: '', password: '' },
        opened: null,
        mfaChallenge: null,
        toast: null,
        confirmed: true,
        t: key => key,
        apiErrorText: error => (error && error.code) || (error && error.message) || 'loginError',
        async openSession(username) {
            this.opened = { username };
        },
        startMfaLogin(challenge) {
            this.mfaChallenge = challenge;
        },
        showToast(message) {
            this.toast = message;
        },
        async askConfirm({ action }) {
            if (!this.confirmed) {
                return false;
            }
            await action();
            return true;
        }
    };
}

test('created(): without ?oidc= nothing happens', async () => {
    window.location = { search: '', href: 'https://carbure.example.com/portal/' };
    window.history = { replaceState: () => assert.fail('should not be called') };
    const ctx = context();
    await ctx.handleOidcRedirect();
    assert.equal(ctx.opened, null);
    assert.equal(ctx.loginError, null);
});

test('?oidc=ok exchanges the ticket cookie for the session, then clears the URL', async () => {
    window.location = { search: '?oidc=ok', href: 'https://carbure.example.com/portal/?oidc=ok' };
    let replaced = null;
    window.history = { replaceState: (state, title, url) => { replaced = url; } };
    const calls = mockFetch(() => new Response(JSON.stringify({ cookie: true, username: 'user' }), { status: 200 }));
    globalThis.fetch = window.fetch;

    const ctx = context();
    await ctx.handleOidcRedirect();

    assert.equal(calls[0].url, 'https://carbure.example.com/api/user/login/oidc');
    assert.equal(calls[0].options.method, 'POST');
    assert.equal(calls[0].options.credentials, 'same-origin');
    assert.deepEqual(ctx.opened, { username: 'user' });
    assert.equal(replaced, 'https://carbure.example.com/portal/');
});

test('?oidc=ok with an expired ticket (401) shows the translated error', async () => {
    window.location = { search: '?oidc=ok', href: 'https://carbure.example.com/portal/?oidc=ok' };
    window.history = { replaceState: () => {} };
    mockFetch(() => new Response(JSON.stringify({ error: 'Expired', error_code: 'oidc_ticket_invalid' }), { status: 401 }));
    globalThis.fetch = window.fetch;

    const ctx = context();
    await ctx.handleOidcRedirect();

    assert.equal(ctx.opened, null);
    assert.equal(ctx.loginError, 'oidc_ticket_invalid');
});

test('?oidc=error&reason=... shows the translated message per reason, and clears the URL', async () => {
    for (const [reason, key] of [['denied', 'oidcErrorDenied'], ['unknown_user', 'oidcErrorUnknownUser'], ['locked', 'oidcErrorLocked'], ['failed', 'oidcErrorFailed']]) {
        window.location = { search: `?oidc=error&reason=${reason}`, href: `https://carbure.example.com/portal/?oidc=error&reason=${reason}` };
        let replaced = null;
        window.history = { replaceState: (state, title, url) => { replaced = url; } };
        const ctx = context();

        await ctx.handleOidcRedirect();

        assert.equal(ctx.loginError, key, reason);
        assert.equal(replaced, 'https://carbure.example.com/portal/');
    }
});

test('a network failure falls back to the generic login error', async () => {
    window.location = { search: '?oidc=ok', href: 'https://carbure.example.com/portal/?oidc=ok' };
    window.history = { replaceState: () => {} };
    window.fetch = async () => { throw new Error('network down'); };
    globalThis.fetch = window.fetch;

    const ctx = context();
    await ctx.handleOidcRedirect();

    assert.equal(ctx.loginError, 'loginError');
});

test('?oidc=ok asks the second factor of Carbure first when the server answers its challenge', async () => {
    window.location = { search: '?oidc=ok', href: 'https://carbure.example.com/portal/?oidc=ok' };
    window.history = { replaceState: () => {} };
    const challenge = { mfa: true, challenge: 'signed', exp: 1, username: 'admin' };
    mockFetch(() => new Response(JSON.stringify(challenge), { status: 200 }));
    globalThis.fetch = window.fetch;

    const ctx = context();
    await ctx.handleOidcRedirect();

    assert.equal(ctx.opened, null);
    assert.deepEqual(ctx.mfaChallenge, challenge);
    assert.equal(ctx.loginForm.username, 'admin');
});

test('?oidc=linked and ?oidc=link_error show a message, no login', async () => {
    for (const [search, message] of [['?oidc=linked', 'oidcLinked'], ['?oidc=link_error&reason=already_linked', 'oidcErrorAlreadyLinked'], ['?oidc=link_error&reason=???', 'oidcErrorFailed']]) {
        window.location = { search, href: `https://carbure.example.com/portal/${search}` };
        let replaced = null;
        window.history = { replaceState: (state, title, url) => { replaced = url; } };
        window.fetch = async () => assert.fail('no ticket exchange for a link');
        globalThis.fetch = window.fetch;
        const ctx = context();

        await ctx.handleOidcRedirect();

        assert.equal(ctx.toast, message, search);
        assert.equal(ctx.loginError, null);
        assert.equal(replaced, 'https://carbure.example.com/portal/');
    }
});

test('linkOidc sends the password and the code, then goes to the provider', async () => {
    const sent = [];
    let assigned = null;
    window.location = { search: '', href: 'https://carbure.example.com/portal/', assign: url => { assigned = url; } };
    const ctx = context({ linkOidc: async (password, code) => { sent.push([password, code]); return { url: 'https://auth.example.com/authorize?x=1' }; } });
    ctx.oidcPassword = 'secret';
    ctx.oidcCode = ' 123456 ';

    await ctx.linkOidc();

    assert.deepEqual(sent, [['secret', '123456']]);
    assert.equal(assigned, 'https://auth.example.com/authorize?x=1');
    assert.equal(ctx.oidcPassword, '');
    assert.equal(ctx.oidcCode, '');
});

test('linkOidc without a code sends null, a refusal is shown and the form kept', async () => {
    const sent = [];
    const ctx = context({ linkOidc: async (password, code) => { sent.push([password, code]); throw Object.assign(new Error('Wrong'), { code: 'current_password_invalid' }); } });
    ctx.oidcPassword = 'wrong';

    await ctx.linkOidc();

    assert.deepEqual(sent, [['wrong', null]]);
    assert.equal(ctx.oidcError, 'current_password_invalid');
    assert.equal(ctx.oidcBusy, false);
    assert.equal(ctx.oidcPassword, 'wrong');
});

test('unlinkOidc unlinks once confirmed and reloads the status; cancelled, nothing is sent', async () => {
    let unlinked = 0;
    let linked = true;
    const api = {
        unlinkOidc: async () => { unlinked++; linked = false; return { linked: false }; },
        fetchOidc: async () => ({ enabled: true, linked, linked_at: null })
    };
    const cancelled = context(api);
    cancelled.confirmed = false;
    await cancelled.unlinkOidc();
    assert.equal(unlinked, 0);

    const ctx = context(api);
    await ctx.unlinkOidc();
    assert.equal(unlinked, 1);
    assert.deepEqual(ctx.oidcStatus, { enabled: true, linked: false, linked_at: null });
    assert.equal(ctx.toast, 'oidcUnlinked');
});

test('loadOidcStatus: an error (older server) hides the block', async () => {
    const ctx = context({ fetchOidc: async () => { throw new Error('404'); } });
    ctx.oidcStatus = { enabled: true };
    await ctx.loadOidcStatus();
    assert.equal(ctx.oidcStatus, null);
});
