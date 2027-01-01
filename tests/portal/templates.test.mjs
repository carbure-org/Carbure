/**
 * templates.test.mjs
 *
 * The templates of the portal are compiled before they are served (#639): nothing in the page
 * needs 'unsafe-eval'. tools/templates checks that portal/templates.js is up to date.
 */

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';

const ROOT = new URL('../../', import.meta.url);
const read = path => readFileSync(new URL(path, ROOT), 'utf8');

test('the CSP of the portal refuses the evaluation of code', () => {
    const [, csp] = read('docker/nginx.conf').match(/set \$csp_portal "([^"]+)"/);
    assert.match(csp, /script-src 'self';/);
    assert.doesNotMatch(csp, /unsafe-eval/);
});

test('the page loads the Vue that has no compiler', () => {
    assert.match(read('portal/index.html'), /<script src="vendor\/vue\.runtime\.global\.prod\.js">/);
});

test('the page and each component have their render function', () => {
    const names = [...read('portal/templates.js').matchAll(/^export const (\w+) =/gm)].map(match => match[1]);
    const components = readdirSync(new URL('portal/components/', ROOT)).map(file => file.replace(/\.js$/, ''));
    assert.deepEqual(names.sort(), ['page', ...components].sort());
});
