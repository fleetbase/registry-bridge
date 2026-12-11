import { get } from '@ember/object';

/**
 * How each verdict looks: the InfoBlock type and icon.
 */
export const VERDICTS = {
    ready: { type: 'success', icon: 'circle-check' },
    needs_update: { type: 'warning', icon: 'circle-exclamation' },
    unavailable: { type: 'danger', icon: 'circle-xmark' },
};

/**
 * Reason codes the server sends (ServiceCatalog::compatibility) that have
 * their own sentence; anything else falls back to the verdict's default.
 */
export const REASONS = [
    'ok',
    'core_too_old',
    'console_too_old',
    'core_too_new',
    'console_too_new',
    'hosting',
    'no_release',
    'not_registered',
    'needs_console_build',
    'not_on_cloud',
    'not_shipped',
    'missing_extension',
    'extension_too_new',
    'extension_too_old',
];

/** Reasons about another extension the release needs (`compat.extensions`), and the entries each one names. */
const EXTENSION_REASONS = {
    missing_extension: (compatibility) => compatibility.missing ?? [],
    extension_too_new: (compatibility) => (compatibility.mismatched ?? []).filter((extension) => extension.fit === 'newer'),
    extension_too_old: (compatibility) => (compatibility.mismatched ?? []).filter((extension) => extension.fit === 'older'),
};

/**
 * The extensions a reason is about, as sentence parameters: their names, the ranges the release needs and the
 * versions installed here, each joined with commas.
 *
 * @return {{ name: String, range: String, installed: String, count: Number }}
 */
export function extensionParams(compatibility = {}, reason) {
    const entries = (EXTENSION_REASONS[reason]?.(compatibility) ?? []).filter((entry) => entry && typeof entry === 'object');
    const join = (key, fallback) => entries.map((entry) => entry[key] || fallback).join(', ');

    return { name: join('name', '?'), range: join('range', '*'), installed: join('installed', '?'), count: entries.length };
}

/**
 * "Can I install this?" for an extension, in plain words first: a verdict
 * label (Ready to install / Needs a Fleetbase update first / Not available
 * here, or Not on Fleetbase Cloud yet) and one sentence why. The version ranges and this
 * instance's versions are kept as `technical` lines for a details view.
 *
 * Reads `meta.compatibility`; listings from an API without it fall back to
 * the raw `meta.compat` ranges as technical lines and no verdict.
 *
 * @param {Object} intl
 * @param {Object} extension
 * @return {{ verdict: String|null, label: String|null, reason: String|null, type: String, icon: String, technical: Array<String> }|null}
 */
export default function compatibilityVerdict(intl, extension) {
    const t = (key, options) => intl.t(`registry-bridge.compatibility.${key}`, options);
    const compatibility = get(extension ?? {}, 'meta.compatibility');
    const raw = get(extension ?? {}, 'meta.compat') ?? {};
    const requires = compatibility?.requires ?? {
        console: raw.console ?? raw.fleetbase ?? raw['@fleetbase/console'] ?? null,
        api: raw.api ?? raw['core-api'] ?? raw['fleetbase/core-api'] ?? null,
    };
    const current = compatibility?.current ?? {};

    const technical = [];
    if (requires.console || requires.api) {
        technical.push(t('requires', { console: requires.console ?? '*', api: requires.api ?? '*' }));
    }
    if (current.console || current.api) {
        technical.push(t('current', { console: current.console ?? '?', api: current.api ?? '?' }));
    }
    // The extensions the release builds on, with what this instance has of each
    for (const extension of Array.isArray(requires.extensions) ? requires.extensions : []) {
        if (extension && typeof extension === 'object' && extension.package) {
            const name = extension.name || extension.package;
            const range = extension.range || '*';
            technical.push(extension.fit === 'missing' ? t('requires-extension-missing', { name, range }) : t('requires-extension', { name, range, installed: extension.installed || '?' }));
        }
    }

    const verdict = compatibility?.verdict;
    if (!VERDICTS[verdict]) {
        return technical.length ? { verdict: null, label: null, reason: null, type: 'info', icon: 'code-compare', technical } : null;
    }

    let reason = REASONS.includes(compatibility.reason) ? compatibility.reason : `default-${verdict}`;
    if (reason === 'hosting') {
        // Which kind of instance the extension is for: Fleetbase Cloud or self-hosted.
        reason = get(extension, 'meta.hosting') === 'cloud' ? 'hosting-cloud' : 'hosting-self-hosted';
    }
    const params = EXTENSION_REASONS[reason] ? extensionParams(compatibility, reason) : {};
    if (EXTENSION_REASONS[reason] && params.count === 0) {
        // An older API named no extension: fall back to the verdict's own sentence
        reason = `default-${verdict}`;
    }

    // Fleetbase Cloud has not added it yet, or another extension needs the update: say that rather than the general label
    let label = t(`verdicts.${reason === 'not_on_cloud' ? 'not_on_cloud' : verdict}`);
    if (reason === 'extension_too_old') {
        label = t('verdicts.needs_extension_update', params);
    }

    return {
        verdict,
        label,
        reason: t(`reasons.${reason}`, params),
        ...VERDICTS[verdict],
        technical,
    };
}
