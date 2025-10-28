<?php
namespace MagicLinks\Utils;

if (!defined('ABSPATH'))
    exit;

/** --------------------------
 * Value Object del Magic Link
 * -------------------------- */
final class MagicLink
{
    public int $post_id;
    public string $token;
    public int $user_id;
    public string $redirect_url;
    /** @var array<string,mixed> */
    public array $payload;

    /**
     * @param array<string,mixed> $payload
     */
    public function __construct(int $post_id, string $token, int $user_id, string $redirect_url, array $payload = [])
    {
        $this->post_id = $post_id;
        $this->token = $token;
        $this->user_id = $user_id;
        $this->redirect_url = $redirect_url;
        $this->payload = $payload;
    }
}

/** --------------------------
 * Repositorio
 * -------------------------- */
interface MagicLinkRepositoryInterface
{
    public function findByToken(string $token): ?MagicLink;
}

final class WordPressMagicLinkRepository implements MagicLinkRepositoryInterface
{
    private string $cpt = 'magic_link';
    private string $metaToken = '_magic_token';
    private string $metaUser = '_magic_user_id';
    private string $metaRedirect = '_magic_redirect_url';
    private string $metaPayload = '_magic_payload_kv';

    public function findByToken(string $token): ?MagicLink
    {
        if ($token === '')
            return null;

        $ids = get_posts([
            'post_type' => $this->cpt,
            'post_status' => 'any',
            'posts_per_page' => 1,
            'no_found_rows' => true,
            'fields' => 'ids',
            'meta_query' => [
                ['key' => $this->metaToken, 'value' => $token, 'compare' => '=']
            ]
        ]);
        if (!$ids)
            return null;

        $post_id = (int) $ids[0];
        $user_id = (int) get_post_meta($post_id, $this->metaUser, true);
        $redirect = (string) get_post_meta($post_id, $this->metaRedirect, true);

        $payload = [];
        $raw = (string) get_post_meta($post_id, $this->metaPayload, true);
        if ($raw !== '') {
            $dec = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($dec)) {
                $payload = ['pairs' => $dec];
            }
        }

        return new MagicLink($post_id, $token, max(0, $user_id), esc_url_raw($redirect), $payload);
    }
}

/** --------------------------
 * Proveedor de token
 * -------------------------- */
interface TokenProviderInterface
{
    /** @param array<string,mixed> $request */
    public function detectToken(array $request): ?string;
}

final class RequestTokenProvider implements TokenProviderInterface
{
    public function detectToken(array $request): ?string
    {
        // Prioriza cookie
        $cookie_name = apply_filters('magic/token_cookie_name', 'magic_tk');
        if (!empty($_COOKIE[$cookie_name])) {
            $v = sanitize_text_field((string) $_COOKIE[$cookie_name]);
            if ($v !== '')
                return $v;
        }
        foreach (['tk', 'ffq_tk', 'ffq_token', 'token'] as $k) {
            if (!empty($request[$k])) {
                $val = sanitize_text_field(is_string($request[$k]) ? $request[$k] : (string) $request[$k]);
                if ($val !== '')
                    return $val;
            }
        }
        return null;
    }
}

/** --------------------------
 * Servicio de dominio
 * -------------------------- */
final class MagicLinkUtils
{
    private MagicLinkRepositoryInterface $repo;
    private TokenProviderInterface $tokenProvider;

    public function __construct(
        ?MagicLinkRepositoryInterface $repo = null,
        ?TokenProviderInterface $tokenProvider = null
    ) {
        $this->repo = $repo ?: new WordPressMagicLinkRepository();
        $this->tokenProvider = $tokenProvider ?: new RequestTokenProvider();
    }

    public function getUserIdByToken(string $token): int
    {
        $ml = $this->repo->findByToken($token);
        return $ml ? $ml->user_id : 0;
    }

    public function resolveUserForCurrentRequest(): int
    {
        if (is_user_logged_in())
            return (int) get_current_user_id();
        $tk = $this->tokenProvider->detectToken($_REQUEST ?? []);
        if ($tk)
            return $this->getUserIdByToken($tk);
        return 0;
    }
}

/** --------------------------
 * Helpers globales (BC)
 * -------------------------- */
namespace {
    if (!defined('ABSPATH'))
        exit;

    // Token (cookie o request)
    if (!function_exists('magic_detect_request_token')) {
        function magic_detect_request_token(): ?string
        {
            $p = new \MagicLinks\Utils\RequestTokenProvider();
            return $p->detectToken($_REQUEST ?? []);
        }
    }

    // User por token
    if (!function_exists('magic_user_by_token')) {
        function magic_user_by_token(string $token): int
        {
            $svc = new \MagicLinks\Utils\MagicLinkUtils();
            return $svc->getUserIdByToken($token);
        }
    }

    // Resolver usuario actual (login o token)
    if (!function_exists('magic_resolve_user')) {
        function magic_resolve_user(): int
        {
            if (is_user_logged_in())
                return (int) get_current_user_id();
            $svc = new \MagicLinks\Utils\MagicLinkUtils();
            return $svc->resolveUserForCurrentRequest();
        }
    }

    // Normalizador URL
    if (!function_exists('magic_normalize_url')) {
        function magic_normalize_url(string $url): string
        {
            if ($url === '')
                return '';
            $p = wp_parse_url($url);
            if (!$p || empty($p['host']))
                return '';
            $scheme = isset($p['scheme']) ? strtolower($p['scheme']) : (is_ssl() ? 'https' : 'http');
            $host = strtolower($p['host']);
            $path = isset($p['path']) ? rtrim($p['path'], '/') : '';
            if ($path === '')
                $path = '/';
            return "{$scheme}://{$host}{$path}";
        }
    }

    // URL actual
    if (!function_exists('magic_current_url')) {
        function magic_current_url(): string
        {
            $scheme = is_ssl() ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? '';
            $uri = $_SERVER['REQUEST_URI'] ?? '/';
            return esc_url_raw("{$scheme}://{$host}{$uri}");
        }
    }

    // Validez del token
    if (!function_exists('magic_resolve_token_valid')) {
        function magic_resolve_token_valid(): bool
        {
            $token = magic_detect_request_token();
            if (!$token)
                return false;

            $repo = new \MagicLinks\Utils\WordPressMagicLinkRepository();
            $link = $repo->findByToken($token);

            return (bool) apply_filters('magic/token_valid', (bool) $link, $link);
        }
    }

    /**
     * API: puede_usar? (semipúblico)
     * @param array{enforce_redirect?:bool} $args
     * @return array{allowed:bool, reason:string, ctx:array<string,mixed>}
     */
    if (!function_exists('magic_can_access')) {
        function magic_can_access(array $args = []): array
        {
            $enforce = !empty($args['enforce_redirect']);
            $allowed = (is_user_logged_in() || magic_resolve_token_valid());
            $ctx = [
                'enforce' => $enforce,
                'from_redirect' => false,
                'to_redirect' => false,
                'redirect' => '',
                'referer' => '',
                'current' => ''
            ];

            if ($allowed && $enforce) {
                $redirect_url = '';
                $token = magic_detect_request_token();

                if ($token) {
                    $repo = new \MagicLinks\Utils\WordPressMagicLinkRepository();
                    $ml = $repo->findByToken($token);
                    if ($ml && !empty($ml->redirect_url))
                        $redirect_url = (string) $ml->redirect_url;
                }

                if ($redirect_url) {
                    $norm_redirect = magic_normalize_url($redirect_url);
                    $norm_referer = magic_normalize_url((string) wp_get_raw_referer());
                    $norm_current = magic_normalize_url(magic_current_url());

                    $from_redirect = ($norm_redirect && $norm_referer && $norm_redirect === $norm_referer);
                    $to_redirect = ($norm_redirect && $norm_current && $norm_redirect === $norm_current);

                    $ctx = array_merge($ctx, [
                        'redirect' => $norm_redirect,
                        'referer' => $norm_referer,
                        'current' => $norm_current,
                        'from_redirect' => $from_redirect,
                        'to_redirect' => $to_redirect
                    ]);

                    if (!($from_redirect || $to_redirect)) {
                        $allowed = false;
                    }

                    do_action('magic/redirect_context_checked', $allowed, $ctx);
                }
            }

            return ['allowed' => (bool) $allowed, 'reason' => $allowed ? 'ok' : 'unauthorized', 'ctx' => $ctx];
        }
    }

    // Enforcer (401) usable fuera de shortcode
    if (!function_exists('magic_require_access')) {
        function magic_require_access(array $args = [])
        {
            $res = magic_can_access($args);
            if (!$res['allowed']) {
                wp_die(
                    'No tienes permiso para acceder a este recurso. (401 Unauthorized)',
                    'Acceso No Autorizado',
                    ['response' => 401, 'back_link' => true]
                );
                exit;
            }
            return true;
        }
    }
}
