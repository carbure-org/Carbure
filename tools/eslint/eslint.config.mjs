// Lint of the JavaScript of the portal and of its tests (ESLint, flat configuration).
// Run from the root of the project (CI Lint job, pre-commit hook):
//   cd tools/eslint && npm ci && npm run lint
import js from '@eslint/js';
import globals from 'globals';

/** Functions of portal/i18n.js (a classic script) used by the ES modules of the portal */
const I18N_GLOBALS = ['t', 'currentLocale', 'intlLocale', 'setLocale', 'loadLocale', 'showLocaleError', 'apiErrorText',
    'serverVersion', 'serverDemo', 'serverCurrency'];

export default [
    // Third-party libraries, served as they are published, and the generated render functions
    { ignores: ['portal/vendor/**', 'portal/templates.js', 'swagger/vendor/**', 'tests/e2e/node_modules/**', 'tests/e2e/playwright-report/**', 'tests/e2e/test-results/**', 'tools/eslint/node_modules/**'] },

    js.configs.recommended,

    {
        rules: {
            // An error caught on purpose without being read (storage refused, JSON that is
            // not one...) and a property left out by destructuring ({ session: _session, ...user })
            'no-unused-vars': ['error', { caughtErrors: 'none', varsIgnorePattern: '^_', argsIgnorePattern: '^_', ignoreRestSiblings: true }]
        }
    },

    // The portal: ES modules run by the browser, without bundler. Vue is the global build
    // (portal/vendor), and the texts come from i18n.js, a classic script loaded before them
    {
        files: ['portal/**/*.js'],
        languageOptions: {
            ecmaVersion: 2023,
            sourceType: 'module',
            globals: {
                ...globals.browser,
                Vue: 'readonly',
                ...Object.fromEntries(I18N_GLOBALS.map(name => [name, 'readonly']))
            }
        }
    },

    // Classic scripts of the page (<script src>), whose functions are globals of the
    // page; the unit tests load them through module.exports
    {
        files: ['portal/i18n.js', 'portal/theme.js'],
        languageOptions: {
            sourceType: 'script',
            globals: { ...globals.browser, module: 'readonly' }
        },
        rules: {
            // Their top-level functions are used by the page, not by the file itself
            'no-unused-vars': ['error', { vars: 'local', caughtErrors: 'none' }],
            'no-redeclare': ['error', { builtinGlobals: false }]
        }
    },

    // Tests: Node (portal unit tests, Playwright). A Playwright fixture is requested by
    // naming it in the parameters ({ adminPage }), even when the test does not read it
    {
        files: ['tests/portal/**/*.mjs', 'tests/e2e/**/*.js'],
        languageOptions: {
            ecmaVersion: 2023,
            globals: { ...globals.node, ...globals.browser }
        },
        rules: {
            'no-unused-vars': ['error', { args: 'none', caughtErrors: 'none', varsIgnorePattern: '^_', ignoreRestSiblings: true }]
        }
    }
];
