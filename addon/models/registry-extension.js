import Model, { attr, belongsTo, hasMany } from '@ember-data/model';
import { computed } from '@ember/object';
import { format as formatDate, formatDistanceToNow, isValid as isValidDate } from 'date-fns';

/**
 * A Registry Service listing as the bridge maps it (`ServiceCatalog::transform`), decorated with this
 * instance's install and licence state.
 *
 * One record per listing, filled from two payloads: list entries (Discover, a category, search, Installed,
 * Purchased, "More in this category") and the extension page's detail. Only the detail carries `description`,
 * `promotional_text`, `languages`, `primary_language`, the link URLs, `copyright`, `screenshots` and `versions`;
 * a list entry leaves those keys out, so loading a list keeps what the detail gave the record. That is why
 * `versions` is an attribute of its own and not part of `meta`, which every payload replaces whole.
 */
/** Shown for a listing without an icon image. */
export const DEFAULT_EXTENSION_ICON = 'https://flb-assets.s3.ap-southeast-1.amazonaws.com/static/default-extension-icon.svg';

export default class RegistryExtensionModel extends Model {
    /** @ids */
    @attr('string') uuid;
    @attr('string') public_id;
    @attr('string') category_uuid;

    /** @relationships */
    @belongsTo('category') category;
    @hasMany('file') screenshots;

    /** @attributes */
    @attr('string', { defaultValue: DEFAULT_EXTENSION_ICON }) icon_url;
    @attr('string') name;
    @attr('string') subtitle;
    @attr('string') description;
    @attr('string') promotional_text;
    @attr('string') fa_icon;
    @attr('string') slug;
    @attr('string') version;
    @attr('string', { defaultValue: 'published' }) status;
    @attr('string') category_name;
    @attr('string') publisher_name;
    @attr('boolean') payment_required;
    @attr('number') price;
    @attr('number') sale_price;
    @attr('boolean') on_sale;
    @attr('string', { defaultValue: 'USD' }) currency;
    /** `free`, `one_time` or `subscription`; a subscription is priced by its first plan, billed every `price_interval` */
    @attr('string') price_model;
    @attr('string') price_interval;
    /** a subscription's plans, `{interval, amount}` with the monthly plan first */
    @attr('array') plans;
    /** days of free trial before a subscription's first charge */
    @attr('number') trial_days;
    @attr('number') installs_count;
    @attr('string') website_url;
    @attr('string') repo_url;
    @attr('string') support_url;
    @attr('string') privacy_policy_url;
    @attr('string') tos_url;
    @attr('string') copyright;
    @attr('string') primary_language;
    @attr('array') tags;
    @attr('array') languages;
    @attr('boolean', { defaultValue: false }) is_featured;
    @attr('string') featured_at;
    @attr('array') highlights;
    @attr('array') setup_steps;
    @attr('array') adds_to;
    /** published releases, newest first (`{id, version, channel, published_at}`); only the detail sends them */
    @attr('array') versions;
    @attr('string') auto_update;
    @attr('object') auto_update_last;
    /** `hosting`, `compat`, `package_names`, `publisher`, `licence`, `install_blocked_code`, `install_blocked_reason`, `purchase_available`, … */
    @attr('object') meta;
    @attr('boolean') is_purchased;
    /** true when the organization may install the paid listing: bought, or given access (a grant) */
    @attr('boolean') is_licensed;
    /** subscribed and not ended (`meta.subscription` has its state) */
    @attr('boolean') is_subscribed;
    @attr('boolean') is_installed;
    @attr('boolean') is_author;
    /** false when this instance cannot install the listing; `meta.install_blocked_reason` says why */
    @attr('boolean', { defaultValue: true }) is_installable;
    @attr('string') source;
    /** installed release, newest compatible release, and whether they differ */
    @attr('string') current_bundle_version;
    @attr('string') installed_version;
    @attr('string') latest_version;
    @attr('boolean', { defaultValue: false }) update_available;

    /** @dates */
    @attr('date') published_at;
    @attr('date') created_at;
    @attr('date') updated_at;

    /** @computed */
    @computed('updated_at') get updatedAgo() {
        if (!isValidDate(this.updated_at)) {
            return null;
        }

        return formatDistanceToNow(this.updated_at);
    }

    @computed('updated_at') get updatedAt() {
        if (!isValidDate(this.updated_at)) {
            return null;
        }

        return formatDate(this.updated_at, 'MMMM, dd yyyy');
    }
}
