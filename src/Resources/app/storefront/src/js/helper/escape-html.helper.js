/**
 * The listing plugin builds the labels of active filters as an HTML string, without escaping.
 */
export function escapeHtml(value) {
    return escapeSanitizedHtml(value?.replace(/&/g, '&amp;'));
}

/**
 * For snippets that went through sw_sanitize: "&" is already encoded, but quotes are not.
 */
export function escapeSanitizedHtml(value) {
    return value
        ?.replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}
