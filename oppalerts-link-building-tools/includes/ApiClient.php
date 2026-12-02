<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

################################################################################
class OppAlerts_ApiClient
{
	public const AUTH_BASE = 'https://auth.oppalerts.com';
	public const API_BASE  = 'https://api.oppalerts.com/v1';
	public const PR_BASE   = 'https://pagerank-api.oppalerts.com/api';
	public const SCOPE     = 'api:read';

	private OppAlerts_Store $store;
	private string $last_error = '';

	//============================================================================
	public function __construct(OppAlerts_Store $store)
	{
		$this->store = $store;
	}

	//----------------------------------------------------------------------------
	public function LastError(): string
	{
		return $this->last_error;
	}

	//----------------------------------------------------------------------------
	public function IsConnected(): bool
	{
		$auth = $this->store->GetAuth();
		if ($auth === false) {
			return false;
		}
		return ((string) ($auth['access_token'] ?? '')) !== '';
	}

	//----------------------------------------------------------------------------
	/** @return string|false */
	public function StartOAuth(string $redirect_uri)
	{
		$this->last_error = '';
		$auth             = $this->store->GetAuth();
		$client_id        = is_array($auth) ? (string) ($auth['client_id'] ?? '') : '';
		$saved_redirect   = is_array($auth) ? (string) ($auth['redirect_uri'] ?? '') : '';

		if ($client_id === '' || $saved_redirect !== $redirect_uri)
		{
			$reg = $this->registerClient($redirect_uri);
			if ($reg === false) {
				return false;
			}
			$client_id = $reg;
		}

		$verifier  = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$challenge = rtrim(
			strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'),
			'='
		);
		$state = bin2hex(random_bytes(16));

		$saved = $this->store->Set(
			OppAlerts_Store::KEY_OAUTH_FLOW,
			[
				'state'        => $state,
				'verifier'     => $verifier,
				'client_id'    => $client_id,
				'redirect_uri' => $redirect_uri,
				'created_at'   => time(),
			]
		);
		if (!$saved) {
			$this->last_error = 'Could not save OAuth state.';
			return false;
		}

		$query = http_build_query(
			[
				'response_type'         => 'code',
				'client_id'             => $client_id,
				'redirect_uri'          => $redirect_uri,
				'scope'                 => self::SCOPE,
				'state'                 => $state,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
			],
			'',
			'&',
			PHP_QUERY_RFC3986
		);

		return self::AUTH_BASE . '/authorize?' . $query;
	}

	//----------------------------------------------------------------------------
	public function FinishOAuth(string $code, string $state): bool
	{
		$this->last_error = '';
		$flow             = $this->store->Get(OppAlerts_Store::KEY_OAUTH_FLOW);
		$this->store->Delete(OppAlerts_Store::KEY_OAUTH_FLOW);

		if ($flow === false) {
			$this->last_error = 'OAuth session expired. Please try signing in again.';
			return false;
		}

		$expected_state = (string) ($flow['state'] ?? '');
		$created_at     = (int) ($flow['created_at'] ?? 0);
		if ($expected_state === '' || !hash_equals($expected_state, $state)) {
			$this->last_error = 'Invalid OAuth state. Please try signing in again.';
			return false;
		}
		if (time() - $created_at > 900) {
			$this->last_error = 'OAuth sign-in timed out. Please try again.';
			return false;
		}

		$resp = wp_remote_post(
			self::AUTH_BASE . '/token',
			[
				'timeout' => 20,
				'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
				'body'    => [
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'redirect_uri'  => (string) ($flow['redirect_uri'] ?? ''),
					'client_id'     => (string) ($flow['client_id'] ?? ''),
					'code_verifier' => (string) ($flow['verifier'] ?? ''),
				],
			]
		);

		if (is_wp_error($resp)) {
			$this->last_error = $resp->get_error_message();
			return false;
		}

		$status = (int) wp_remote_retrieve_response_code($resp);
		$body   = json_decode((string) wp_remote_retrieve_body($resp), true);
		if ($status < 200 || $status >= 300 || !is_array($body)) {
			$this->last_error = $this->extractError($body, 'OAuth token exchange failed.');
			return false;
		}

		$access = (string) ($body['access_token'] ?? '');
		if ($access === '') {
			$this->last_error = 'OAuth server did not return an access token.';
			return false;
		}

		$expires_in = (int) ($body['expires_in'] ?? 86400);
		return $this->store->SaveAuth(
			[
				'type'          => 'oauth',
				'client_id'     => (string) ($flow['client_id'] ?? ''),
				'redirect_uri'  => (string) ($flow['redirect_uri'] ?? ''),
				'access_token'  => $access,
				'refresh_token' => (string) ($body['refresh_token'] ?? ''),
				'expires_at'    => time() + max(60, $expires_in - 60),
				'scope'         => (string) ($body['scope'] ?? self::SCOPE),
			]
		);
	}

	//----------------------------------------------------------------------------
	/** @return array|false */
	public function Post(string $path, array $params = [])
	{
		$this->last_error = '';
		$token            = $this->getValidToken();
		if ($token === false) {
			$this->last_error = 'Not connected to OppAlerts.';
			return false;
		}

		$res = $this->rawApiPost($path, $params, $token);
		if ($res !== false) {
			return $res;
		}

		if ($this->last_error === 'one_at_a_time') {
			sleep(2);
			return $this->rawApiPost($path, $params, $token);
		}

		if ($this->last_error === 'unauthorized' && $this->refreshToken()) {
			$new_token = $this->getValidToken();
			if ($new_token !== false) {
				return $this->rawApiPost($path, $params, $new_token);
			}
		}

		return false;
	}

	//----------------------------------------------------------------------------
	/** @return array|false */
	public function FetchFreePageRankHistory(string $host)
	{
		$this->last_error = '';
		$clean            = $this->NormalizeHost($host);
		if ($clean === '') {
			$this->last_error = 'Invalid host name.';
			return false;
		}

		$url  = self::PR_BASE . '/history/' . rawurlencode($clean);
		$resp = wp_remote_get(
			$url,
			[
				'timeout' => 15,
				'headers' => ['Accept' => 'application/json'],
			]
		);

		if (is_wp_error($resp)) {
			$this->last_error = $resp->get_error_message();
			return false;
		}

		$status = (int) wp_remote_retrieve_response_code($resp);
		$body   = json_decode((string) wp_remote_retrieve_body($resp), true);
		if ($status === 429) {
			$this->last_error = 'Free PageRank API rate limit reached. Try again later.';
			return false;
		}
		if ($status < 200 || $status >= 300 || !is_array($body)) {
			$this->last_error = 'Free PageRank API returned HTTP ' . $status . '.';
			return false;
		}
		if (($body['status'] ?? '') === 'error') {
			$this->last_error = (string) ($body['error_message'] ?? 'Free PageRank API error.');
			return false;
		}

		return $body;
	}

	//----------------------------------------------------------------------------
	public function NormalizeHost(string $input): string
	{
		$input = trim(strtolower($input));
		if ($input === '') {
			return '';
		}
		if (strpos($input, '://') !== false) {
			$parsed = wp_parse_url($input, PHP_URL_HOST);
			$input  = is_string($parsed) ? $parsed : '';
		} else {
			$parts = explode('/', $input, 2);
			$input = $parts[0];
		}
		$input = rtrim($input, '.');
		$input = preg_replace('/^www\./', '', $input) ?? $input;
		if (
			$input === '' ||
			strlen($input) > 128 ||
			strpos($input, '.') === false ||
			!preg_match('/^[a-z0-9._-]+$/', $input)
		) {
			return '';
		}
		return $input;
	}

	//----------------------------------------------------------------------------
	/** @return string|false */
	private function registerClient(string $redirect_uri)
	{
		$site_name = (string) get_bloginfo('name');
		$label     = 'OppAlerts WordPress (' . ($site_name !== '' ? $site_name : home_url()) . ')';

		$resp = wp_remote_post(
			self::AUTH_BASE . '/register',
			[
				'timeout' => 20,
				'headers' => ['Content-Type' => 'application/json'],
				'body'    => wp_json_encode(
					[
						'client_name'                => substr($label, 0, 100),
						'redirect_uris'              => [$redirect_uri],
						'grant_types'                => ['authorization_code', 'refresh_token'],
						'response_types'             => ['code'],
						'token_endpoint_auth_method' => 'none',
					]
				),
			]
		);

		if (is_wp_error($resp)) {
			$this->last_error = $resp->get_error_message();
			return false;
		}

		$status = (int) wp_remote_retrieve_response_code($resp);
		$body   = json_decode((string) wp_remote_retrieve_body($resp), true);
		if ($status < 200 || $status >= 300 || !is_array($body)) {
			$this->last_error = $this->extractError(
				$body,
				'OAuth client registration failed.'
			);
			return false;
		}

		$client_id = (string) ($body['client_id'] ?? '');
		if ($client_id === '') {
			$this->last_error = 'OAuth server did not return a client_id.';
			return false;
		}
		return $client_id;
	}

	//----------------------------------------------------------------------------
	/** @return string|false */
	private function getValidToken()
	{
		$auth = $this->store->GetAuth();
		if ($auth === false) {
			return false;
		}
		$access = (string) ($auth['access_token'] ?? '');
		if ($access === '') {
			return false;
		}
		if (($auth['type'] ?? '') === 'oauth') {
			$expires_at = (int) ($auth['expires_at'] ?? 0);
			if ($expires_at > 0 && time() >= $expires_at) {
				if (!$this->refreshToken()) {
					return false;
				}
				$auth = $this->store->GetAuth();
				return is_array($auth) ? (string) ($auth['access_token'] ?? '') : false;
			}
		}
		return $access;
	}

	//----------------------------------------------------------------------------
	private function refreshToken(): bool
	{
		$auth = $this->store->GetAuth();
		if ($auth === false || ($auth['type'] ?? '') !== 'oauth') {
			return false;
		}
		$refresh   = (string) ($auth['refresh_token'] ?? '');
		$client_id = (string) ($auth['client_id'] ?? '');
		if ($refresh === '' || $client_id === '') {
			return false;
		}

		$resp = wp_remote_post(
			self::AUTH_BASE . '/token',
			[
				'timeout' => 20,
				'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
				'body'    => [
					'grant_type'    => 'refresh_token',
					'refresh_token' => $refresh,
					'client_id'     => $client_id,
				],
			]
		);

		if (is_wp_error($resp)) {
			return false;
		}

		$status = (int) wp_remote_retrieve_response_code($resp);
		$body   = json_decode((string) wp_remote_retrieve_body($resp), true);
		if ($status < 200 || $status >= 300 || !is_array($body)) {
			return false;
		}

		$access = (string) ($body['access_token'] ?? '');
		if ($access === '') {
			return false;
		}

		$auth['access_token'] = $access;
		if (!empty($body['refresh_token'])) {
			$auth['refresh_token'] = (string) $body['refresh_token'];
		}
		$expires_in         = (int) ($body['expires_in'] ?? 86400);
		$auth['expires_at'] = time() + max(60, $expires_in - 60);

		return $this->store->SaveAuth($auth);
	}

	//----------------------------------------------------------------------------
	/** @return array|false */
	private function rawApiPost(string $path, array $params, string $token)
	{
		$url  = self::API_BASE . '/' . ltrim($path, '/');
		$json = empty($params) ? '{}' : wp_json_encode($params);
		if (!is_string($json)) {
			$this->last_error = 'Failed to encode request JSON.';
			return false;
		}

		$resp = wp_remote_post(
			$url,
			[
				'timeout' => 25,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				],
				'body'    => $json,
			]
		);

		if (is_wp_error($resp)) {
			$this->last_error = $resp->get_error_message();
			return false;
		}

		$status = (int) wp_remote_retrieve_response_code($resp);
		$body   = json_decode((string) wp_remote_retrieve_body($resp), true);

		if ($status === 401) {
			$this->last_error = 'unauthorized';
			return false;
		}
		if ($status === 429 && is_array($body) && ($body['error'] ?? '') === 'one_at_a_time') {
			$this->last_error = 'one_at_a_time';
			return false;
		}
		if ($status < 200 || $status >= 300 || !is_array($body)) {
			$this->last_error = $this->extractError($body, 'API returned HTTP ' . $status . '.');
			return false;
		}

		return $body;
	}

	//----------------------------------------------------------------------------
	/** @param mixed $body */
	private function extractError($body, string $fallback): string
	{
		if (is_array($body)) {
			$desc = (string) ($body['error_description'] ?? $body['error'] ?? '');
			if ($desc !== '') {
				return $desc;
			}
		}
		return $fallback;
	}
}

