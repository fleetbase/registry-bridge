import DOMPurify from 'dompurify';

/**
 * What publisher-written rich text (a listing's promotional text) may contain: the tags and attribute the
 * registry's Studio editor produces. Everything else is dropped; the text inside unknown tags is kept, while
 * scripts, styles, frames and their content go entirely. DOMPurify also drops `javascript:` and other unsafe links.
 */
export const ALLOWED = Object.freeze({
    ALLOWED_TAGS: ['p', 'br', 'strong', 'b', 'em', 'i', 'h2', 'h3', 'ul', 'ol', 'li', 'a', 'code', 'div'],
    ALLOWED_ATTR: ['href'],
});

/**
 * Escape text so it renders as text.
 */
export function escapeHtml(text) {
    return String(text ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

/**
 * Publisher-written HTML, safe to render: sanitised with the allow-list above, or escaped as plain text when
 * DOMPurify cannot run (no DOM). Links open in a new tab, away from the console.
 *
 * @param {String} html
 * @return {String}
 */
export default function sanitizeHtml(html) {
    const text = String(html ?? '');
    if (text.trim() === '') {
        return '';
    }

    if (!DOMPurify.isSupported) {
        return escapeHtml(text);
    }

    const fragment = DOMPurify.sanitize(text, { ...ALLOWED, RETURN_DOM_FRAGMENT: true });
    for (const link of fragment.querySelectorAll('a[href]')) {
        link.setAttribute('target', '_blank');
        link.setAttribute('rel', 'noopener noreferrer nofollow');
    }

    const container = document.createElement('div');
    container.appendChild(fragment);

    return container.innerHTML;
}
