/**
 * labModule.test.mjs
 *
 * Unit tests of the texts of the suspicious transactions (ScamPrint, #695).
 */

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createLabModule } from '../../portal/modules/labModule.js';

const { suspicionSignal } = createLabModule(() => null).methods;
const portal = { t: key => `[${key}]` };

test('suspicionSignal: a signal computed by the server is translated', () => {
    assert.deepEqual(suspicionSignal.call(portal, { id: 's-montant-signature', text: 'Montant' }), { text: '[suspicionAmount]', lang: null });
});

test('suspicionSignal: a pattern of the referential keeps its description, in French', () => {
    assert.deepEqual(suspicionSignal.call(portal, { id: 'h-domaine', text: 'Un domaine' }), { text: 'Un domaine', lang: 'fr' });
    assert.deepEqual(suspicionSignal.call(portal, { id: 'h-domaine', text: null }), { text: 'h-domaine', lang: 'fr' });
});
