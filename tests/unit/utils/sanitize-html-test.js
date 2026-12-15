import { module, test } from 'qunit';
import sanitizeHtml, { escapeHtml } from '@fleetbase/registry-bridge-engine/utils/sanitize-html';

/**
 * Parse the result the way the page will, so the assertions look at elements, not at string shapes.
 */
function parse(html) {
    const template = document.createElement('template');
    template.innerHTML = html;
    return template.content;
}

module('Unit | Utility | sanitize-html', function () {
    test('scripts, event handlers, frames and styles are removed', function (assert) {
        const html = sanitizeHtml(
            '<p onclick="alert(1)">Hi<script>alert(1)</script></p><img src=x onerror="alert(1)"><iframe src="https://example.com"></iframe><style>body{display:none}</style><svg><script>alert(1)</script></svg><div style="color:red">ok</div>'
        );
        const content = parse(html);

        assert.strictEqual(content.querySelectorAll('script, img, iframe, style, svg').length, 0);
        assert.notOk(html.includes('onclick'), 'no inline handler');
        assert.notOk(html.includes('onerror'), 'no inline handler');
        assert.notOk(html.includes('style='), 'no inline style');
        assert.notOk(html.includes('alert'), 'no script text');
        assert.strictEqual(content.textContent, 'Hiok');
    });

    test('javascript: and data: links lose their href; safe links open in a new tab', function (assert) {
        const content = parse(sanitizeHtml('<a href="javascript:alert(1)">a</a><a href="data:text/html,<script>alert(1)</script>">b</a><a href="https://example.com/docs" title="t">c</a>'));
        const [a, b, c] = content.querySelectorAll('a');

        assert.notOk(a.hasAttribute('href'));
        assert.notOk(b.hasAttribute('href'));
        assert.strictEqual(c.getAttribute('href'), 'https://example.com/docs');
        assert.strictEqual(c.getAttribute('target'), '_blank');
        assert.strictEqual(c.getAttribute('rel'), 'noopener noreferrer nofollow');
        assert.notOk(c.hasAttribute('title'), 'only href is kept');
    });

    test('the formatting Studio produces is kept', function (assert) {
        const html = '<h2>Title</h2><p><strong>Bold</strong> <em>it</em> <code>x</code><br></p><ul><li>one</li></ul><ol><li>two</li></ol>';

        assert.strictEqual(sanitizeHtml(html), html);
    });

    test('unknown tags keep their text', function (assert) {
        assert.strictEqual(sanitizeHtml('<span class="x">kept</span> <font>too</font>'), 'kept too');
    });

    test('nothing in, nothing out', function (assert) {
        assert.strictEqual(sanitizeHtml(null), '');
        assert.strictEqual(sanitizeHtml(undefined), '');
        assert.strictEqual(sanitizeHtml('   '), '');
    });

    test('escapeHtml renders markup as text', function (assert) {
        assert.strictEqual(escapeHtml('<b a="1">&\'</b>'), '&lt;b a=&quot;1&quot;&gt;&amp;&#39;&lt;/b&gt;');
    });
});
