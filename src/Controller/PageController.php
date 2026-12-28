<?php
/** The three pages of the web interface, rendered by PHP so that the operator's notice and links are part of them. */
declare(strict_types=1);

namespace Tschueller\DevImages\Controller;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Http\Request;
use Tschueller\DevImages\Http\Response;

/** GET /, /docs/ and /credits/: the templates in src/Pages with the optional footer links and disclaimer, and the installed version. */
final class PageController
{
    private const HEADERS = [
        'Content-Security-Policy' => "default-src 'self'; img-src 'self' data: blob:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'no-cache',
    ];

    /** @param Config $config Holds the "site" settings. */
    public function __construct(private Config $config)
    {
    }

    /**
     * Renders a page; "/docs" and "/credits" are redirected to the address with the trailing slash.
     *
     * @param Request      $req  The request (unused; part of the route handler signature).
     * @param list<string> $args Page name ("docs" or "credits", none for the start page) and its trailing slash.
     */
    public function __invoke(Request $req, array $args): Response
    {
        $page = $args[0] ?? 'home';
        if ($page !== 'home' && !isset($args[1])) {
            return Response::redirect("/$page/", 301);
        }
        // These variables are used by the template.
        $footerLinks = $this->footerLinks();
        $version = self::escape(ApiController::VERSION);
        $notice = $this->notice();
        ob_start();
        include dirname(__DIR__) . "/Pages/$page.php"; // $page comes from the route's fixed list
        return Response::bytes((string) ob_get_clean(), 'text/html; charset=utf-8')->withAll(self::HEADERS);
    }

    /** The configured links, to be appended to the text of the page footer. */
    private function footerLinks(): string
    {
        $html = '';
        foreach (['repository_url' => 'GitHub', 'imprint_url' => 'Legal notice', 'privacy_url' => 'Privacy policy', 'disclaimer_url' => 'Disclaimer'] as $key => $label) {
            $url = (string) $this->config->get("site.$key");
            if ($url !== '') {
                $html .= ' &middot; <a href="' . self::escape($url) . '">' . $label . '</a>';
            }
        }
        return $html;
    }

    /** The short disclaimer as an info box with plain text, or nothing. The templates place it after their introduction. */
    private function notice(): string
    {
        $text = (string) $this->config->get('site.disclaimer_notice');
        if ($text === '') {
            return '';
        }
        $url = (string) $this->config->get('site.disclaimer_url');
        $more = $url === '' ? '' : ' <a href="' . self::escape($url) . '">Learn more</a>';
        $icon = '<svg viewBox="0 0 20 20" aria-hidden="true" focusable="false"><circle cx="10" cy="10" r="8.25" fill="none" stroke="currentColor" stroke-width="1.5"/>'
            . '<path d="M10 9.25v4.5M10 6.25v.01" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>';
        return '<div class="site-notice" role="note" aria-label="Disclaimer">' . $icon . '<p>' . self::escape($text) . $more . '</p></div>';
    }

    /**
     * Makes a configured value safe for HTML text and attributes.
     *
     * @param string $value Operator's text or address.
     */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
