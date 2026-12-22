import assert from 'node:assert/strict';
import { test } from 'node:test';

import { ConnectionNotice, describeLostConnection } from '../../assets/map/connection_notice.js';

const NOW = new Date(2026, 11, 22, 18, 0);

const expectedTexts = [
    { name: 'the same day', lastUpdateAt: new Date(2026, 11, 22, 14, 5), text: 'Connexion perdue. Dernière mise à jour des positions à 14h05.' },
    { name: 'a round hour', lastUpdateAt: new Date(2026, 11, 22, 14, 0), text: 'Connexion perdue. Dernière mise à jour des positions à 14h.' },
    { name: 'a morning hour', lastUpdateAt: new Date(2026, 11, 22, 8, 5), text: 'Connexion perdue. Dernière mise à jour des positions à 8h05.' },
    { name: 'the day before', lastUpdateAt: new Date(2026, 11, 21, 14, 5), text: 'Connexion perdue. Dernière mise à jour des positions le 21/12 à 14h05.' },
    { name: 'the same day of another year', lastUpdateAt: new Date(2025, 11, 22, 14, 5), text: 'Connexion perdue. Dernière mise à jour des positions le 22/12 à 14h05.' },
    { name: 'a one-digit day and month', lastUpdateAt: new Date(2026, 2, 5, 0, 0), text: 'Connexion perdue. Dernière mise à jour des positions le 05/03 à 0h.' },
    { name: 'no update yet', lastUpdateAt: null, text: 'Connexion perdue. Positions pas encore reçues.' },
];

for (const { name, lastUpdateAt, text } of expectedTexts) {
    test(`text of the notice: ${name}`, () => {
        assert.equal(describeLostConnection(lastUpdateAt, NOW), text);
    });
}

test('the notice is written once as long as its text is the same, then hidden', () => {
    let writeCount = 0;
    let text = '';
    const element = {
        hidden: true,
        get textContent() {
            return text;
        },
        set textContent(newText) {
            writeCount += 1;
            text = newText;
        },
    };
    const connectionNotice = new ConnectionNotice(element);

    connectionNotice.show(null);
    connectionNotice.show(null);

    assert.equal(element.hidden, false);
    assert.equal(text, 'Connexion perdue. Positions pas encore reçues.');
    assert.equal(writeCount, 1);

    connectionNotice.hide();

    assert.equal(element.hidden, true);
    assert.equal(text, '');
});
