/**
 * Lab Module
 *
 * Administration > Lab (administrators): experimental options, off by default. For now
 * the check of the labels of the transactions against ScamPrint, an open referential of
 * the labels of suspicious bank transactions (GET/PUT /lab). Also the details the
 * household sees on a flagged transaction: where to report a fraud (GET /lab/scamprint).
 *
 * @module labModule
 */

/** Translation of the signals computed by the server (Carbure\Lib\ScamSignals) */
const SUSPICION_SIGNALS = {
    's-nouveau-creancier-sepa': 'suspicionNewCreditor',
    's-montant-signature': 'suspicionAmount',
    's-micro-virement-puis-prelevement': 'suspicionMicroTransfer',
    's-petit-paiement-puis-recurrent': 'suspicionSecondPayment'
};

/**
 * Creates the lab mixin for Vue components
 * @param {Function} getApiService - Returns the API service
 * @returns {Object} Vue mixin
 */
export function createLabModule(getApiService) {
    return {
        data() {
            return {
                // State of the option ScamPrint (GET /lab): enabled, version, entries, checked_at, error...
                labScamprint: null,
                loadingLab: false,
                switchingScamprint: false,
                // Where to report a fraud, for a flagged transaction (GET /lab/scamprint), read once
                scamprintInfo: null,
                // Date of the made-up flagged transaction of the preview: today, YYYY-MM-DD
                labScamprintPreviewDate: new Date().toISOString().slice(0, 10)
            };
        },

        methods: {
            /**
             * Reads the state of the lab options (administrators)
             * @returns {Promise<void>}
             */
            async loadLab() {
                this.loadingLab = true;
                try {
                    this.labScamprint = (await getApiService().fetchLab()).scamprint;
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                } finally {
                    this.loadingLab = false;
                }
            },

            /**
             * Turns the check against ScamPrint on or off (administrators); on, the server
             * downloads the referential at once
             * @param {Event} [event] - Change of the switch: shown again as saved when refused
             * @returns {Promise<void>}
             */
            async toggleScamprint(event) {
                const enabled = !(this.labScamprint && this.labScamprint.enabled);
                this.switchingScamprint = true;
                try {
                    this.labScamprint = (await getApiService().updateLab({ scamprint: enabled })).scamprint;
                    this.scamprintInfo = null;
                    this.showToast(this.t(this.labScamprint.enabled ? 'labScamprintOnToast' : 'labScamprintOffToast'));
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                } finally {
                    this.switchingScamprint = false;
                    if (event && event.target) {
                        event.target.checked = Boolean(this.labScamprint && this.labScamprint.enabled);
                    }
                }
            },

            /**
             * Reads where to report a fraud, once, for the detail of a flagged transaction
             * @returns {Promise<void>}
             */
            async loadScamprintInfo() {
                if (this.scamprintInfo) {
                    return;
                }
                try {
                    this.scamprintInfo = await getApiService().fetchScamprintInfo();
                } catch (error) {
                    // The detail is shown without the places to report a fraud
                    this.scamprintInfo = null;
                }
            },

            /**
             * Text of a signal of a suspicious transaction: the signals computed by the server
             * are translated, the patterns of the referential have a description in French
             * @param {{id: string, text: string|null}} signal - The signal
             * @returns {{text: string, lang: string|null}} lang: null for the language of the portal
             */
            suspicionSignal(signal) {
                const key = SUSPICION_SIGNALS[signal.id];
                return key ? { text: this.t(key), lang: null } : { text: signal.text || signal.id, lang: 'fr' };
            },

            /**
             * Text of the confidence of a reported label
             * @param {string} confidence - low, medium or high
             * @returns {string}
             */
            scamConfidenceText(confidence) {
                const keys = { low: 'scamConfidence_low', medium: 'scamConfidence_medium', high: 'scamConfidence_high' };
                return this.t(keys[confidence] || keys.low);
            }
        }
    };
}
