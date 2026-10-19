<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Sanitasi HTML rich content (editor ala Word) sebelum disimpan.
 *
 * Kontrak keamanan:
 * - Allowlist ketat: tidak ada script, tidak ada atribut on*, tidak ada javascript: URI
 * - Iframe HANYA untuk embed YouTube/Vimeo (semua varian URL canonical)
 * - Konten tenant admin = input UNTRUSTED, bahkan dari admin sekalipun
 */
class RichContentSanitizer
{
    public static function clean(string $html): string
    {
        $config = HTMLPurifier_Config::createDefault();

        $cachePath = dirname(__DIR__, 2).'/storage/app/purifier';

        if (! is_dir($cachePath)) {
            mkdir($cachePath, 0755, true);
        }

        $config->set('Cache.SerializerPath', $cachePath);
        $config->set('HTML.DefinitionID', 'SecurAware rich content');
        $config->set('HTML.DefinitionRev', 3);
        $config->set('HTML.Allowed', 'p[class],div[class],figure[class],figcaption,ul,ol,li,strong,em,u,br,hr,h2,h3,h4,blockquote,a[href|target],img[src|alt|class],iframe[src|width|height|frameborder]');
        $config->set('HTML.SafeIframe', true);
        $config->set('URI.SafeIframeRegexp', '%^https://(?:www\.youtube(?:-nocookie)?\.com/embed/[a-zA-Z0-9_-]+|player\.vimeo\.com/video/[0-9]+)(?:[?#][^\s]*)?$%D');
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        $config->set('Attr.AllowedClasses', [
            'align-left',
            'align-center',
            'align-right',
            'align-justify',
            'media-size-small',
            'media-size-medium',
            'media-size-large',
            'media-size-full',
            'callout',
            'callout-info',
            'callout-tip',
            'callout-warning',
            'callout-remember',
            'callout-success',
            'callout-danger',
        ]);
        $config->set('AutoFormat.AutoParagraph', true);
        $config->set('AutoFormat.RemoveEmpty', true);

        if ($definition = $config->maybeGetRawHTMLDefinition()) {
            $definition->addElement('figure', 'Block', 'Flow', 'Common', ['class' => 'Class']);
            $definition->addElement('figcaption', 'Block', 'Flow', 'Common');
        }

        $sanitized = (new HTMLPurifier($config))->purify($html);

        return self::normalizeEmptyParagraphs($sanitized);
    }

    public static function cleanCourseArticle(string $html): string
    {
        $sanitized = self::clean($html);
        if ($sanitized === '') {
            return '';
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="course-article-root">'.$sanitized.'</div>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        $root = $document->getElementById('course-article-root');
        if (! $root instanceof DOMElement) {
            return '';
        }

        foreach (iterator_to_array($root->getElementsByTagName('iframe')) as $iframe) {
            $iframe->parentNode?->removeChild($iframe);
        }

        foreach (iterator_to_array($root->getElementsByTagName('img')) as $image) {
            $source = $image->getAttribute('src');
            if (preg_match('#^/course-media/[1-9][0-9]*$#', $source) !== 1) {
                $image->parentNode?->removeChild($image);
            }
        }

        $normalized = '';
        foreach ($root->childNodes as $node) {
            $normalized .= $document->saveHTML($node);
        }

        return self::normalizeEmptyParagraphs($normalized);
    }

    /**
     * Sanitize authoritative Tabletop rich content with a deliberately narrow
     * allowlist. TTX injects never need embedded media, layout classes, forms,
     * or inline styling.
     */
    public static function cleanTtxRichContent(string $html): string
    {
        return self::cleanNarrowRichContent($html, 'SecurAware TTX rich content', 1, true);
    }

    /**
     * Sanitize CTF learning content without allowing embedded media. Hint and
     * post-solve review HTML is learner-facing and must remain safe even when
     * authored by a privileged Platform user.
     */
    public static function cleanCtfRichContent(string $html): string
    {
        return self::cleanNarrowRichContent($html, 'SecurAware CTF rich content', 1, false);
    }

    private static function cleanNarrowRichContent(
        string $html,
        string $definitionId,
        int $definitionRevision,
        bool $allowHttpLinks,
    ): string {
        $config = HTMLPurifier_Config::createDefault();
        $cachePath = dirname(__DIR__, 2).'/storage/app/purifier';

        if (! is_dir($cachePath)) {
            mkdir($cachePath, 0755, true);
        }

        $config->set('Cache.SerializerPath', $cachePath);
        $config->set('HTML.DefinitionID', $definitionId);
        $config->set('HTML.DefinitionRev', $definitionRevision);
        $config->set('HTML.Allowed', 'p,br,strong,em,u,h2,h3,h4,ul,ol,li,blockquote,a[href|target]');
        $allowedSchemes = ['https' => true, 'mailto' => true];
        if ($allowHttpLinks) {
            $allowedSchemes['http'] = true;
        }
        $config->set('URI.AllowedSchemes', $allowedSchemes);
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        $config->set('AutoFormat.AutoParagraph', false);
        $config->set('AutoFormat.RemoveEmpty', true);

        $sanitized = (new HTMLPurifier($config))->purify($html);
        if ($sanitized === '') {
            return '';
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="narrow-rich-content-root">'.$sanitized.'</div>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        $root = $document->getElementById('narrow-rich-content-root');
        if (! $root instanceof DOMElement) {
            return '';
        }

        foreach (iterator_to_array($root->getElementsByTagName('a')) as $anchor) {
            if (str_starts_with(trim($anchor->getAttribute('href')), '//')) {
                $anchor->removeAttribute('href');
            }
            if (! $anchor->hasAttribute('href')) {
                while ($anchor->firstChild !== null) {
                    $anchor->parentNode?->insertBefore($anchor->firstChild, $anchor);
                }
                $anchor->parentNode?->removeChild($anchor);

                continue;
            }
            if ($anchor->getAttribute('target') === '_blank') {
                $anchor->setAttribute('rel', 'noopener noreferrer');
            } else {
                $anchor->removeAttribute('rel');
            }
        }

        $normalized = '';
        foreach ($root->childNodes as $node) {
            $normalized .= $document->saveHTML($node);
        }

        return self::normalizeEmptyParagraphs($normalized);
    }

    private static function normalizeEmptyParagraphs(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="rich-content-root">'.$html.'</div>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        $root = $document->getElementById('rich-content-root');
        if (! $root instanceof DOMElement) {
            return $html;
        }

        $previousWasEmptyParagraph = false;
        foreach (iterator_to_array($root->childNodes) as $node) {
            if ($node->nodeType === XML_TEXT_NODE && trim($node->textContent) === '') {
                continue;
            }

            $isEmptyParagraph = self::isEmptyParagraph($node);
            if ($isEmptyParagraph && $previousWasEmptyParagraph) {
                $root->removeChild($node);

                continue;
            }

            $previousWasEmptyParagraph = $isEmptyParagraph;
        }

        $normalized = '';
        foreach ($root->childNodes as $node) {
            $normalized .= $document->saveHTML($node);
        }

        return $normalized;
    }

    private static function isEmptyParagraph(DOMNode $node): bool
    {
        if (! $node instanceof DOMElement || strtolower($node->tagName) !== 'p') {
            return false;
        }

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && strtolower($child->tagName) !== 'br') {
                return false;
            }

            if ($child->nodeType === XML_TEXT_NODE && trim($child->textContent) !== '') {
                return false;
            }
        }

        return true;
    }
}
