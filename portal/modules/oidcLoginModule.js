/**
 * OIDC Login Module
 *
 * Single sign-on (src/resources/Oidc.php).
 *
 * Login: the provider sends the browser back to the login screen with ?oidc=ok (the
 * ticket cookie it just set is exchanged for the session with a plain POST; the Carbure
 * second factor may be asked first) or ?oidc=error&reason=<denied|unknown_user|locked|
 * failed> (a translated message, never a token exchange).
 *
 * Link, from the profile: the user confirms his password (and the code of his
 * authenticator app), the browser goes to the provider and comes back with ?oidc=linked
 * or ?oidc=link_error&reason=... (a message).
 *
 * The query parameters are removed from the address once read.
 *
 * @module oidcLoginModule
 */

import { responseError } from '../services/apiService.js';

/** Translation key of each reason given by the callback (closed list, src/resources/Oidc.php::REASONS) */
const REASON_KEYS = {
    denied: 'oidcErrorDenied',
    unknown_user: 'oidcErrorUnknownUser',
    already_linked: 'oidcErrorAlreadyLinked',
    locked: 'oidcErrorLocked',
    failed: 'oidcErrorFailed'
};

/** Statuses of ?oidc= given by the callback */
const STATUSES = ['ok', 'error', 'linked', 'link_error'];

/** How long the message of a link stays shown (milliseconds): the page is still loading */
const LINK_TOAST_DURATION = 6000;

/**
 * Result of the single sign-on carried by the URL of the page (?oidc=ok, ?oidc=linked,
 * or ?oidc=error / link_error&reason=...)
 * @param {string} search - location.search
 * @returns {{status: string, reason: string|null}|null} null if there is none
 */
export function oidcResultOf(search) {
    const params = new URLSearchParams(search);
    const status = params.get('oidc');
    if (!STATUSES.includes(status)) {
        return null;
    }
    return { status, reason: params.get('reason') };
}

/**
 * Message of a failed single sign-on, translated; an unrecognized reason falls back to
 * the generic failure
 * @param {string|null} reason - denied, unknown_user, already_linked, locked, failed (or anything else)
 * @param {Function} t - Translation function (key) => string
 * @returns {string}
 */
export function oidcErrorMessage(reason, t) {
    return t(REASON_KEYS[reason] || REASON_KEYS.failed);
}

/**
 * The address of the page without the oidc/reason query parameters
 * @param {string} href - location.href
 * @returns {string}
 */
export function oidcClearedUrl(href) {
    const url = new URL(href);
    url.searchParams.delete('oidc');
    url.searchParams.delete('reason');
    return url.toString();
}

/**
 * Creates the OIDC login module mixin
 * @param {Function} getApiService - Function that returns the API service instance (profile: status, link, unlink)
 * @returns {Object} Vue mixin
 */
export function createOidcLoginModule(getApiService) {
    return {
        data() {
            return {
                // Profile: answer of GET /user/oidc, confirmation of a link
                oidcStatus: null,
                oidcPassword: '',
                oidcCode: '',
                oidcBusy: false,
                oidcError: null
            };
        },

        created() {
            this.handleOidcRedirect();
        },

        methods: {
            /**
             * Reads ?oidc=... once at load, removes it from the address, then: a link
             * shows its result; a login exchanges the ticket cookie for the session, or
             * shows the translated error
             * @returns {Promise<void>}
             */
            async handleOidcRedirect() {
                const result = oidcResultOf(window.location.search);
                if (!result) {
                    return;
                }
                window.history.replaceState({}, '', oidcClearedUrl(window.location.href));

                if (result.status === 'linked' || result.status === 'link_error') {
                    const message = result.status === 'linked' ? this.t('oidcLinked') : oidcErrorMessage(result.reason, this.t);
                    this.showToast(message, LINK_TOAST_DURATION);
                    return;
                }
                if (result.status === 'error') {
                    this.loginError = oidcErrorMessage(result.reason, this.t);
                    return;
                }
                await this.exchangeOidcTicket();
            },

            /**
             * Exchanges the ticket cookie for the session; the second factor of Carbure
             * (mfaModule) is asked first when the server answers its challenge
             * @returns {Promise<void>}
             */
            async exchangeOidcTicket() {
                try {
                    const response = await fetch(`${this.apiBaseUrl}/user/login/oidc`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        credentials: 'same-origin'
                    });
                    const text = await response.text();
                    if (!response.ok) {
                        this.loginError = this.apiErrorText(responseError(response.status, text, this.t('loginError')));
                        return;
                    }
                    const data = JSON.parse(text);
                    if (data.mfa) {
                        this.loginForm.username = data.username;
                        this.startMfaLogin(data);
                        return;
                    }
                    await this.openSession(data.username);
                } catch (error) {
                    this.loginError = this.t('loginError');
                }
            },

            /**
             * Loads the single sign-on of the profile
             * @returns {Promise<void>}
             */
            async loadOidcStatus() {
                try {
                    this.oidcStatus = await getApiService().fetchOidc();
                } catch (error) {
                    this.oidcStatus = null;
                }
            },

            /**
             * Links the account of the provider: the password (and the code of the
             * authenticator app) confirmed, the browser goes to the provider
             * @returns {Promise<void>}
             */
            async linkOidc() {
                this.oidcBusy = true;
                this.oidcError = null;
                try {
                    const { url } = await getApiService().linkOidc(this.oidcPassword, this.oidcCode.trim() || null);
                    this.oidcPassword = '';
                    this.oidcCode = '';
                    window.location.assign(url);
                } catch (error) {
                    this.oidcError = this.apiErrorText(error);
                    this.oidcBusy = false;
                }
            },

            /**
             * Unlinks the account of the provider (after a confirmation)
             * @returns {Promise<void>}
             */
            async unlinkOidc() {
                const unlinked = await this.askConfirm({
                    title: this.t('oidcUnlink'),
                    message: this.t('oidcUnlinkConfirm'),
                    confirmLabel: this.t('oidcUnlink'),
                    icon: 'link_off',
                    danger: true,
                    action: () => getApiService().unlinkOidc()
                });
                if (!unlinked) {
                    return;
                }
                await this.loadOidcStatus();
                this.showToast(this.t('oidcUnlinked'));
            }
        }
    };
}
