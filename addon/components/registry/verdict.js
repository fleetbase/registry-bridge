import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import compatibilityVerdict, { extensionParams } from '../../utils/compatibility';
import { unavailableKey, verdictOf } from '../../utils/store-model';

const ICONS = { ready: 'check', needs_update: 'circle-exclamation', unavailable: 'circle-xmark' };

/**
 * "Can I install this?" in plain words. `inline` is the one-liner on tiles,
 * rows and the page header ("Works with your Fleetbase"); `card` is the
 * extension page's side card with the reason and, behind Show details, the
 * version ranges for admins.
 *
 * Renders nothing when the API sent no verdict, or for an installed extension
 * (inline), where it would only repeat what Open already says.
 *
 * @argument {Object} extension
 * @argument {String} [variant] inline (default) | short | card
 * @argument {Boolean} [onlyPositive] inline: show only "Works with your Fleetbase" (next to the install button)
 */
export default class RegistryVerdictComponent extends Component {
    @service intl;

    get verdict() {
        return verdictOf(this.args.extension);
    }

    get variant() {
        return ['inline', 'short', 'card'].includes(this.args.variant) ? this.args.variant : 'inline';
    }

    get show() {
        if (!this.verdict) {
            return false;
        }
        if (this.variant === 'card') {
            return true;
        }
        // Inline beside an install button that already says "Can't install yet" / "Not available", only a
        // positive verdict adds anything; the reasons are in the card. Rows and tiles keep every verdict.
        if (this.args.onlyPositive === true && this.verdict !== 'ready') {
            return false;
        }
        return this.args.extension?.is_installed !== true;
    }

    get icon() {
        return ICONS[this.verdict];
    }

    get text() {
        const compatibility = this.args.extension?.meta?.compatibility ?? {};
        if (this.variant !== 'short' && this.verdict === 'needs_update' && compatibility.reason === 'extension_too_old') {
            // Another extension needs the update, not Fleetbase
            const params = extensionParams(compatibility, 'extension_too_old');
            if (params.count > 0) {
                return this.intl.t('registry-bridge.store.verdict.inline.needs_extension_update', params);
            }
        }
        const key = this.verdict === 'unavailable' ? unavailableKey(this.args.extension) : this.verdict;
        return this.intl.t(`registry-bridge.store.verdict.${this.variant === 'short' ? 'short' : 'inline'}.${key}`);
    }

    get detail() {
        const detail = compatibilityVerdict(this.intl, this.args.extension);
        // Installed and fine: say so rather than "Ready to install"
        if (detail && this.args.extension?.is_installed === true && this.verdict === 'ready') {
            return { ...detail, label: this.intl.t('registry-bridge.store.verdict.installed'), reason: this.intl.t('registry-bridge.store.verdict.installed-reason') };
        }
        return detail;
    }
}
