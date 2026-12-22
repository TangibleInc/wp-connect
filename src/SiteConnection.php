<?php

declare(strict_types=1);

namespace Tangible\Connect;

\defined('ABSPATH') || exit;

/**
 * The site's connection to a tangible.one account, and the only code that
 * contacts tangible.one.
 *
 * There is one connection per site, shared by every free Tangible plugin on
 * it. Its option, its verify address and its two actions are the framework's
 * (`tangible\connect`), names and format alike: tangible.one allows a site one
 * verified connection, so a plugin on this package and one on the framework
 * have to share it.
 *
 * The grant, step by step:
 *
 *   start    a state and a PKCE verifier are kept for the admin who asked, and
 *            the browser goes to tangible.one
 *   return   the state and the admin are checked, and the code is exchanged,
 *            server to server, for the site token
 *   confirm  tangible.one calls the verify address back to prove the site is
 *            where it says. The connection works before that succeeds, and a
 *            local site is never asked
 *
 * The token travels only in a request header, over verified TLS: never in a
 * URL, never through the browser, never logged.
 */
final class SiteConnection {
    /** The connection: token, status, account. Shared with the framework. */
    private const OPTION = 'tangible_connect_site';

    /** This site's identity for the grant. Shared with the framework. */
    private const SITE_ID_OPTION = 'tangible_connect_site_id';

    /** What the connected account had already answered, and the connection that said so. */
    private const ANSWERS_OPTION = 'tangible_connect_account_answers';

    private const HEADER = 'X-Tangible-Site-Token';

    /** Our own admin-post actions, nonces and transients. The framework has others, so nothing runs twice. */
    private const PREFIX = 'tangible_wp_connect_';

    /** How long an admin has to approve, in seconds. */
    private const FLOW_TTL = 900;

    /**
     * Add the connection's handlers to WordPress. Safe to call again: every
     * plugin that registers does, and they share one connection.
     */
    public function wire(): void {
        if (false !== has_action('rest_api_init', [$this, 'registerVerifyRoute'])) {
            return;
        }
        add_action('rest_api_init', [$this, 'registerVerifyRoute']);
        add_filter('tangible_site_gate_bypass', [$this, 'letVerifyThroughSiteGate']);
        add_action('tangible_connect_cleared', [$this, 'forgetAccountAnswers']);
        add_action('admin_post_'.self::PREFIX.'start', [$this, 'receiveStart']);
        add_action('admin_post_'.self::PREFIX.'return', [$this, 'receiveReturn']);
        add_action('admin_post_'.self::PREFIX.'confirm', [$this, 'receiveConfirm']);
        add_action('admin_post_'.self::PREFIX.'disconnect', [$this, 'receiveDisconnect']);
    }

    // ── what is known ─────────────────────────────────────────────────────

    /** Whether the site has a working connection, verified or not. */
    public function isConnected(): bool {
        return '' !== $this->storedToken() && \in_array($this->status(), ['unverified', 'active'], true);
    }

    /** Connected, and tangible.one has verified this site's address. */
    public function isVerified(): bool {
        return '' !== $this->storedToken() && 'active' === $this->status();
    }

    /** The site token while connected, else ''. */
    public function token(): string {
        return $this->isConnected() ? $this->storedToken() : '';
    }

    /** The connected account's name, or ''. */
    public function accountName(): string {
        return $this->isConnected() ? $this->text('account_name') : '';
    }

    /** The connected account's email address, partly masked, or ''. */
    public function accountEmail(): string {
        return $this->isConnected() ? $this->text('owner_email_masked') : '';
    }

    /**
     * Whether the connected account had already answered a consent question:
     * 'telemetry_extended' or 'marketing'. Unknown counts as no.
     */
    public function accountHasAnswered(string $wireKey): bool {
        $token = $this->token();
        $known = get_option(self::ANSWERS_OPTION, []);

        return '' !== $token && \is_array($known)
            // The answers of the account behind this connection, not an earlier one's.
            && ($known['connection'] ?? null) === hash('sha256', $token)
            && \in_array($wireKey, (array) ($known['answered'] ?? []), true);
    }

    /**
     * A site tangible.one can never reach to verify: a local address, or a
     * local or development environment. It is never asked to verify.
     */
    public function isLocalSite(): bool {
        $local = \in_array(wp_get_environment_type(), ['local', 'development'], true)
            || $this->isLocalHost((string) wp_parse_url(site_url(), \PHP_URL_HOST));

        return (bool) apply_filters('tangible_connect_is_local_site', $local);
    }

    /** The one plain line under "Connected as …" while the address isn't verified, else ''. */
    public function unverifiedNote(): string {
        if (!$this->isConnected() || $this->isVerified()) {
            return '';
        }

        return $this->isLocalSite()
            ? __('This is a local site, so it\'s linked to your account without the online check.', 'tangible-connect')
            : __('We\'ll finish linking this site once it\'s online.', 'tangible-connect');
    }

    // ── the grant ─────────────────────────────────────────────────────────

    /**
     * A link that starts connecting, for an admin. $returnTo is where they
     * land afterwards; $slug is the plugin whose screen it is on.
     */
    public function startUrl(string $returnTo, string $slug): string {
        return $this->actionUrl('start', ['return_to' => $returnTo, 'plugin' => $slug]);
    }

    /** A link that asks tangible.one to verify the site again, for an admin. */
    public function confirmUrl(string $returnTo): string {
        return $this->actionUrl('confirm', ['return_to' => $returnTo]);
    }

    /** Where the account's owner manages connected sites, on tangible.one. */
    public function manageUrl(): string {
        return $this->appBase().'/websites/connected';
    }

    /**
     * How this admin's last connect, check or disconnect went, once:
     * 'connected', 'denied', 'error', 'verified', 'unverified', 'revoked',
     * 'disconnected', or '' when there is nothing to say.
     */
    public function takeOutcome(): string {
        $key = $this->outcomeKey();
        $outcome = get_transient($key);
        if (!\is_string($outcome)) {
            return '';
        }
        delete_transient($key);

        return $outcome;
    }

    /** A link that disconnects the site, for an admin. */
    public function disconnectUrl(string $returnTo): string {
        return $this->actionUrl('disconnect', ['return_to' => $returnTo]);
    }

    /**
     * Begin a grant for a user. Returns the tangible.one address to send the
     * browser to. Nothing has been sent yet.
     */
    public function start(int $userId, string $returnTo, string $slug): string {
        $state = wp_generate_password(32, false, false);
        $verifier = wp_generate_password(64, false, false);
        $redirect = add_query_arg(
            ['action' => self::PREFIX.'return', '_wpnonce' => wp_create_nonce(self::PREFIX.'return')],
            admin_url('admin-post.php')
        );
        set_transient($this->flowKey($userId), [
            'state' => $state,
            'verifier' => $verifier,
            'redirect_uri' => $redirect,
            'return_to' => $returnTo,
            'plugin' => $slug,
        ], self::FLOW_TTL);

        return add_query_arg(array_map('rawurlencode', [
            'site_url' => site_url(),
            'install_id' => $this->siteId(),
            'state' => $state,
            'code_challenge' => $this->challenge($verifier),
            'code_challenge_method' => 'S256',
            'redirect_uri' => $redirect,
        ]), $this->appBase().'/connect/authorize');
    }

    /**
     * The admin is back from tangible.one. $query is what the address carried;
     * the caller has checked the capability and the nonce.
     *
     * @param array<string, mixed> $query
     *
     * @return array{status: 'connected'|'denied'|'error', return_to: string}
     */
    public function handleReturn(int $userId, array $query): array {
        $flow = get_transient($this->flowKey($userId));
        // Expired, already used, or another user started it.
        if (!\is_array($flow) || empty($flow['state'])) {
            return ['status' => 'error', 'return_to' => admin_url('options-general.php?page='.Hub::PAGE)];
        }
        $returnTo = (string) $flow['return_to'];
        $state = \is_string($query['state'] ?? null) ? $query['state'] : '';
        if (!hash_equals((string) $flow['state'], $state)) {
            return ['status' => 'error', 'return_to' => $returnTo];
        }
        // Single use, whatever happens next.
        delete_transient($this->flowKey($userId));

        if (!empty($query['error'])) {
            return ['status' => 'denied', 'return_to' => $returnTo];
        }
        $code = \is_string($query['code'] ?? null) ? $query['code'] : '';
        $connected = 1 === preg_match('/^tgo_code_[A-Za-z0-9]{32}$/D', $code)
            && $this->exchange($code, $flow, $userId);

        return ['status' => $connected ? 'connected' : 'error', 'return_to' => $returnTo];
    }

    /**
     * Ask tangible.one to verify the site, and store what it answers:
     * 'active', 'unverified' or 'revoked'. A revoked connection is dropped.
     */
    public function confirm(string $slug = ''): string {
        $token = $this->storedToken();
        if ('' === $token) {
            return 'revoked';
        }
        $result = $this->send('/api/v1/connect/confirm', array_filter(['site_url' => site_url(), 'slug' => $slug]), true, $token);
        if (is_wp_error($result)) {
            return $this->isVerified() ? 'active' : 'unverified';
        }
        [$code, $body] = $result;
        $status = $this->normalize($body['status'] ?? '');
        if (401 === $code || 403 === $code || 'revoked' === $status) {
            $this->forget();

            return 'revoked';
        }
        if (200 === $code && '' !== $status) {
            $this->rememberAccountAnswers($body, $token);
        }

        return $this->setStatus(200 === $code && 'active' === $status, $body['reason'] ?? $body['error'] ?? '');
    }

    /** End the connection on tangible.one if it can be reached, and here regardless. */
    public function disconnect(): void {
        $token = $this->storedToken();
        if ('' !== $token) {
            $this->send('/api/v1/connect/disconnect', ['site_url' => site_url()], true, $token);
        }
        $this->forget();
    }

    /** Drop the connection on this site only: tangible.one said it is over. */
    public function forget(): void {
        delete_option(self::OPTION);
        do_action('tangible_connect_cleared');
    }

    /**
     * POST to tangible.one, as this site when it is connected. Returns the
     * response's code and decoded body.
     *
     * @param array<string, mixed> $body
     * @param bool $asSite false leaves the connection out, for what isn't the account's
     *
     * @return array{int, array<string, mixed>}|\WP_Error
     */
    public function post(string $path, array $body, bool $json = true, bool $asSite = true) {
        return $this->send($path, $body, $json, $asSite ? $this->token() : '');
    }

    // ── WordPress calls these ─────────────────────────────────────────────

    public function receiveStart(): never {
        $this->authorize('start');
        $url = $this->start(get_current_user_id(), $this->requestedReturn(), sanitize_key($this->queryText('plugin')));
        // Leaves for tangible.one, on purpose.
        wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }

    public function receiveReturn(): never {
        $this->authorize('return');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- authorize() checked it.
        $result = $this->handleReturn(get_current_user_id(), wp_unslash($_GET));
        $this->setOutcome($result['status']);
        wp_safe_redirect($result['return_to']);
        exit;
    }

    public function receiveConfirm(): never {
        $this->authorize('confirm');
        // Only an unverified public site has anything to check.
        if ($this->isConnected() && !$this->isVerified() && !$this->isLocalSite()) {
            $status = $this->confirm();
            $this->setOutcome('active' === $status ? 'verified' : $status);
        }
        wp_safe_redirect($this->requestedReturn());
        exit;
    }

    public function receiveDisconnect(): never {
        $this->authorize('disconnect');
        $this->disconnect();
        $this->setOutcome('disconnected');
        wp_safe_redirect($this->requestedReturn());
        exit;
    }

    public function registerVerifyRoute(): void {
        register_rest_route('tangible/v1', '/connect/verify', [
            'methods' => 'POST',
            'callback' => [$this, 'answerVerification'],
            // tangible.one is the caller and has no user here; the proof is the authentication.
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Prove to tangible.one that this site holds the token, without showing
     * it. Answers only while the connection is waiting to be verified.
     *
     * @param \WP_REST_Request<array<string, mixed>> $request
     */
    public function answerVerification(\WP_REST_Request $request): \WP_REST_Response {
        $challenge = $request->get_param('challenge');
        if (!\is_string($challenge) || 1 !== preg_match('/^[A-Za-z0-9]{16,128}$/D', $challenge)) {
            return new \WP_REST_Response(['error' => 'invalid_challenge'], 400);
        }
        $token = $this->storedToken();
        if ('' === $token || 'unverified' !== $this->status()) {
            return new \WP_REST_Response(['error' => 'not_pending'], 404);
        }

        return new \WP_REST_Response(['proof' => hash_hmac('sha256', $challenge, hash('sha256', $token))], 200);
    }

    /**
     * Tangible Site Gate closes the REST API on sites that haven't launched,
     * which would stop them ever being verified. Let this one address through.
     *
     * @param mixed $bypass
     */
    public function letVerifyThroughSiteGate($bypass): bool {
        $route = (string) ($GLOBALS['wp']->query_vars['rest_route'] ?? $this->queryText('rest_route'));
        if ('' === $route) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only matched against a fixed path.
            $route = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), \PHP_URL_PATH);
        }

        return $bypass || 1 === preg_match('#/tangible/v1/connect/verify/?$#', $route);
    }

    public function forgetAccountAnswers(): void {
        delete_option(self::ANSWERS_OPTION);
    }

    // ── the grant's parts ─────────────────────────────────────────────────

    /**
     * Trade the code for the site token, and store the connection.
     *
     * @param array<string, mixed> $flow what start() kept
     */
    private function exchange(string $code, array $flow, int $userId): bool {
        $slug = (string) $flow['plugin'];
        $result = $this->send('/api/v1/connect/exchange', array_filter([
            'code' => $code,
            'code_verifier' => $flow['verifier'],
            'site_url' => site_url(),
            'install_id' => $this->siteId(),
            'redirect_uri' => $flow['redirect_uri'],
            'slug' => $slug,
            // Lets tangible.one skip the callback for a local or development site.
            'environment_type' => wp_get_environment_type(),
        ]), true, '');
        if (is_wp_error($result)) {
            return false;
        }
        [$http, $body] = $result;
        $token = $body['token'] ?? null;
        $status = $this->normalize($body['status'] ?? 'unverified');
        if (200 !== $http || !$this->isToken($token) || !\in_array($status, ['unverified', 'active'], true)) {
            return false;
        }

        // Stored before confirm(): tangible.one's callback needs it.
        $account = \is_array($body['account'] ?? null) ? $body['account'] : [];
        update_option(self::OPTION, [
            'token' => $token,
            'status' => $status,
            'site_url' => site_url(),
            'account_name' => sanitize_text_field((string) ($account['name'] ?? '')),
            'owner_email_masked' => sanitize_text_field((string) ($account['owner_email_masked'] ?? '')),
            'connected_at' => time(),
            'connected_by' => $userId,
        ], false);
        $this->rememberAccountAnswers($body, $token);

        if ('unverified' === $status && !$this->isLocalSite() && 'revoked' === $this->confirm($slug)) {
            return false;
        }
        do_action('tangible_connect_connected');

        return true;
    }

    /**
     * Keep what the account had already answered: `skip` means don't ask. A
     * response that doesn't say leaves what is known alone.
     *
     * @param array<string, mixed> $body
     */
    private function rememberAccountAnswers(array $body, string $token): void {
        $ask = $body['onboarding']['ask'] ?? null;
        if (!\is_array($ask)) {
            return;
        }
        update_option(self::ANSWERS_OPTION, [
            'connection' => hash('sha256', $token),
            'answered' => array_map('strval', array_keys($ask, 'skip', true)),
        ], false);
    }

    /** @param mixed $reason */
    private function setStatus(bool $verified, $reason): string {
        $state = $this->state();
        $state['status'] = $verified ? 'active' : 'unverified';
        if ($verified) {
            $state['verified_at'] ??= time();
            unset($state['verify_error']);
        } elseif (\is_string($reason) && '' !== $reason) {
            $state['verify_error'] = sanitize_key($reason);
        }
        update_option(self::OPTION, $state, false);

        return $state['status'];
    }

    /** RFC 7636 S256: base64url(sha256(verifier)), unpadded. */
    private function challenge(string $verifier): string {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** Per admin, so two of them don't read each other's. */
    private function outcomeKey(): string {
        return self::PREFIX.'outcome_'.get_current_user_id();
    }

    private function setOutcome(string $outcome): void {
        set_transient($this->outcomeKey(), $outcome, 300);
    }

    private function flowKey(int $userId): string {
        return self::PREFIX.'flow_'.$userId;
    }

    private function siteId(): string {
        $id = get_option(self::SITE_ID_OPTION, '');
        if (!\is_string($id) || 1 !== preg_match('/^[A-Za-z0-9-]{1,64}$/D', $id)) {
            $id = wp_generate_uuid4();
            update_option(self::SITE_ID_OPTION, $id, false);
        }

        return $id;
    }

    // ── the stored connection ─────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function state(): array {
        $state = get_option(self::OPTION, []);

        return \is_array($state) ? $state : [];
    }

    private function text(string $key): string {
        $value = $this->state()[$key] ?? '';

        return \is_string($value) ? $value : '';
    }

    /** The token whatever its status, or ''. */
    private function storedToken(): string {
        $token = $this->text('token');

        return $this->isToken($token) ? $token : '';
    }

    /**
     * @param mixed $token
     */
    private function isToken($token): bool {
        return \is_string($token) && 1 === preg_match('/^tgo_site_[A-Za-z0-9]{43}$/D', $token);
    }

    private function status(): string {
        return $this->normalize($this->text('status'));
    }

    /**
     * tangible.one's word for a connection, or '' for anything else. Servers
     * before 14 October 2026 said `pending` for what is now `unverified`.
     *
     * @param mixed $status
     */
    private function normalize($status): string {
        if ('pending' === $status) {
            return 'unverified';
        }

        return \in_array($status, ['unverified', 'active', 'revoked'], true) ? $status : '';
    }

    // ── tangible.one ──────────────────────────────────────────────────────

    /**
     * The one place a request leaves the site. TLS is verified, WordPress's
     * default, and nothing here may change that.
     *
     * @param array<string, mixed> $body
     *
     * @return array{int, array<string, mixed>}|\WP_Error
     */
    private function send(string $path, array $body, bool $json, string $token) {
        $headers = ['Accept' => 'application/json'];
        if ($json) {
            $headers['Content-Type'] = 'application/json';
        }
        if ('' !== $token) {
            $headers[self::HEADER] = $token;
        }
        $response = wp_remote_post($this->apiBase().$path, [
            'timeout' => $json ? 20 : 15,
            'headers' => $headers,
            'body' => $json ? (string) wp_json_encode($body) : $body,
        ]);
        if (is_wp_error($response)) {
            return $response;
        }
        $decoded = json_decode(wp_remote_retrieve_body($response), true);

        return [(int) wp_remote_retrieve_response_code($response), \is_array($decoded) ? $decoded : []];
    }

    /**
     * Where the API is. A site points elsewhere with TANGIBLE_CLOUD_API, or
     * TANGIBLE_CLOUD_URL (the updater's setting), in wp-config.php.
     */
    private function apiBase(): string {
        if (\defined('TANGIBLE_CLOUD_API')) {
            return rtrim((string) \constant('TANGIBLE_CLOUD_API'), '/');
        }
        $origin = \defined('TANGIBLE_CLOUD_URL') ? $this->origin((string) \constant('TANGIBLE_CLOUD_URL')) : '';

        return '' !== $origin ? $origin : 'https://api.tangible.one';
    }

    /**
     * Where an admin approves the connection. Derived from the API's address:
     * the code is approved on one and exchanged on the other, so both have to
     * be the same tangible.one.
     */
    private function appBase(): string {
        if (\defined('TANGIBLE_CONNECT_APP_URL')) {
            return rtrim((string) \constant('TANGIBLE_CONNECT_APP_URL'), '/');
        }
        $origin = $this->origin($this->apiBase());

        return $this->appFor('' !== $origin ? $origin : 'https://api.tangible.one');
    }

    /** The app beside an API address: its `api.` label dropped. */
    private function appFor(string $origin): string {
        return (string) preg_replace('#^(https?://)api\.#', '$1', $origin);
    }

    /** scheme://host of an address, or '' when it has neither. */
    private function origin(string $url): string {
        $parts = wp_parse_url($url);
        if (!\is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        return $parts['scheme'].'://'.$parts['host'];
    }

    /**
     * A host only a developer's machine or a private network resolves. The
     * list is tangible.one's too, so the two agree on what is local.
     */
    private function isLocalHost(string $host): bool {
        $host = strtolower(trim($host, '[] .'));
        if ('' === $host) {
            return false;
        }
        if ('localhost' === $host || 1 === preg_match('/\.(local|test|localhost|internal|lan|home\.arpa|ddev\.site|lndo\.site)$/', $host)) {
            return true;
        }
        if (false === filter_var($host, \FILTER_VALIDATE_IP)) {
            return false;
        }

        // Older PHP misses some reserved IPv6 ranges, so loopback and link-local are named.
        return '::1' === $host || str_starts_with($host, 'fe80:')
            || false === filter_var($host, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE);
    }

    // ── requests from wp-admin ────────────────────────────────────────────

    /** @param array<string, string> $args */
    private function actionUrl(string $action, array $args): string {
        return add_query_arg(array_map('rawurlencode', [
            'action' => self::PREFIX.$action,
            '_wpnonce' => wp_create_nonce(self::PREFIX.$action),
        ] + $args), admin_url('admin-post.php'));
    }

    private function authorize(string $action): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'tangible-connect'), '', ['response' => 403]);
        }
        check_admin_referer(self::PREFIX.$action);
    }

    /** Where to go afterwards: an address on this site, else the dashboard. */
    private function requestedReturn(): string {
        return wp_validate_redirect(esc_url_raw($this->queryText('return_to')), admin_url());
    }

    private function queryText(string $key): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- each caller checks and sanitizes for its use.
        $value = wp_unslash($_GET[$key] ?? '');

        return \is_string($value) ? $value : '';
    }
}
