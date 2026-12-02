<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

################################################################################
class OppAlerts_Store
{
	public const TABLE_SUFFIX = 'oppalerts';

	public const KEY_SETTINGS   = 'settings';
	public const KEY_AUTH       = 'auth';
	public const KEY_OAUTH_FLOW = 'oauth_flow';
	public const KEY_DASHBOARD  = 'dashboard';
	public const KEY_PAGERANK   = 'pagerank';
	public const KEY_LINK_GAP   = 'link_gap';
	public const KEY_BACKLINKS  = 'items_backlinks';
	public const KEY_UNLINKED   = 'items_unlinked';
	public const KEY_PROSPECTS  = 'items_prospects';
	public const KEY_SYNC_META  = 'sync_meta';
	public const KEY_FLASH      = 'flash';
	public const CACHE_GROUP    = 'oppalerts';

	private string $table = '';

	//============================================================================
	public function __construct()
	{
		global $wpdb;
		$this->table = $wpdb->prefix . self::TABLE_SUFFIX;
	}

	//----------------------------------------------------------------------------
	public function TableName(): string
	{
		return $this->table;
	}

	//----------------------------------------------------------------------------
	public function CreateTable(): bool
	{
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$this->table} (
			`key` VARCHAR(64) NOT NULL,
			val LONGTEXT NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (`key`)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta($sql);
		return true;
	}

	//----------------------------------------------------------------------------
	public function DropTable(): bool
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$res = $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $this->table));
		return $res !== false;
	}

	//----------------------------------------------------------------------------
	/** @return array|false */
	public function Get(string $key)
	{
		$cached = wp_cache_get($key, self::CACHE_GROUP);
		if (is_array($cached)) {
			return $cached;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$raw = $wpdb->get_var(
			$wpdb->prepare('SELECT val FROM %i WHERE `key` = %s', $this->table, $key)
		);
		if (!is_string($raw) || $raw === '') {
			return false;
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return false;
		}
		wp_cache_set($key, $decoded, self::CACHE_GROUP);
		return $decoded;
	}

	//----------------------------------------------------------------------------
	public function Set(string $key, array $value): bool
	{
		global $wpdb;
		$json = wp_json_encode($value);
		if (!is_string($json)) {
			return false;
		}
		$now = gmdate('Y-m-d H:i:s');
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$res = $wpdb->query(
			$wpdb->prepare(
				'REPLACE INTO %i (`key`, val, updated_at) VALUES (%s, %s, %s)',
				$this->table,
				$key,
				$json,
				$now
			)
		);
		if ($res !== false) {
			wp_cache_set($key, $value, self::CACHE_GROUP);
			return true;
		}
		return false;
	}

	//----------------------------------------------------------------------------
	public function Delete(string $key): bool
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$res = $wpdb->query(
			$wpdb->prepare('DELETE FROM %i WHERE `key` = %s', $this->table, $key)
		);
		wp_cache_delete($key, self::CACHE_GROUP);
		return $res !== false;
	}

	//----------------------------------------------------------------------------
	public function ClearCache(): bool
	{
		$cache_keys = [
			self::KEY_DASHBOARD,
			self::KEY_PAGERANK,
			self::KEY_LINK_GAP,
			self::KEY_BACKLINKS,
			self::KEY_UNLINKED,
			self::KEY_PROSPECTS,
			self::KEY_SYNC_META,
		];
		foreach ($cache_keys as $k) {
			$this->Delete($k);
		}
		return true;
	}

	//----------------------------------------------------------------------------
	public function GetFootprint(): array
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS row_count, COALESCE(SUM(OCTET_LENGTH(val)), 0) AS bytes FROM %i',
				$this->table
			),
			ARRAY_A
		);
		if (!is_array($row)) {
			return ['rows' => 0, 'bytes' => 0];
		}
		return [
			'rows'  => (int) ($row['row_count'] ?? 0),
			'bytes' => (int) ($row['bytes'] ?? 0),
		];
	}

	//----------------------------------------------------------------------------
	public function GetSettings(): array
	{
		$site_host = wp_parse_url(home_url(), PHP_URL_HOST);
		$host      = is_string($site_host) ? strtolower($site_host) : '';
		$host      = preg_replace('/^www\./', '', $host) ?? $host;

		$defaults = [
			'campaign_id'            => 0,
			'campaign_label'         => '',
			'featured_opp_id'        => 0,
			'pr_domain_source'       => 'campaign',
			'custom_pr_domains'      => $host !== '' ? [$host] : [],
			'sync_schedule'          => 'weekly',
			'cron_hour'              => wp_rand(1, 4),
			'cron_minute'            => wp_rand(0, 59),
			'widget_pagerank'        => true,
			'widget_opportunities'   => true,
		];

		$saved = $this->Get(self::KEY_SETTINGS);
		if ($saved === false) {
			return $defaults;
		}
		return array_merge($defaults, $saved);
	}

	//----------------------------------------------------------------------------
	public function SaveSettings(array $settings): bool
	{
		return $this->Set(self::KEY_SETTINGS, $settings);
	}

	//----------------------------------------------------------------------------
	/** @return array|false */
	public function GetAuth()
	{
		$row = $this->Get(self::KEY_AUTH);
		if ($row === false) {
			return false;
		}
		$cipher = (string) ($row['enc'] ?? '');
		if ($cipher === '') {
			return false;
		}
		$plain = $this->decrypt($cipher);
		if ($plain === false) {
			return false;
		}
		$data = json_decode($plain, true);
		if (!is_array($data)) {
			return false;
		}
		return $data;
	}

	//----------------------------------------------------------------------------
	public function SaveAuth(array $auth): bool
	{
		$plain = wp_json_encode($auth);
		if (!is_string($plain)) {
			return false;
		}
		$cipher = $this->encrypt($plain);
		if ($cipher === false) {
			return false;
		}
		return $this->Set(self::KEY_AUTH, ['enc' => $cipher]);
	}

	//----------------------------------------------------------------------------
	public function ClearAuth(): bool
	{
		$this->Delete(self::KEY_OAUTH_FLOW);
		return $this->Delete(self::KEY_AUTH);
	}

	//----------------------------------------------------------------------------
	private function deriveKey(): string
	{
		return hash('sha256', wp_salt('auth') . '|oppalerts_token', true);
	}

	//----------------------------------------------------------------------------
	/** @return string|false */
	private function encrypt(string $plain)
	{
		$key = $this->deriveKey();

		if (function_exists('sodium_crypto_secretbox')) {
			$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$box   = sodium_crypto_secretbox($plain, $nonce, $key);
			return 'v1s:' . base64_encode($nonce . $box);
		}

		if (function_exists('openssl_encrypt')) {
			$iv  = random_bytes(12);
			$tag = '';
			$enc = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
			if ($enc === false) {
				return false;
			}
			return 'v1g:' . base64_encode($iv . $tag . $enc);
		}

		return false;
	}

	//----------------------------------------------------------------------------
	/** @return string|false */
	private function decrypt(string $encoded)
	{
		$key = $this->deriveKey();

		if (strpos($encoded, 'v1s:') === 0)
		{
			if (!function_exists('sodium_crypto_secretbox_open')) {
				return false;
			}
			$raw = base64_decode(substr($encoded, 4), true);
			if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
				return false;
			}
			$nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$box   = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$plain = sodium_crypto_secretbox_open($box, $nonce, $key);
			return is_string($plain) ? $plain : false;
		}

		if (strpos($encoded, 'v1g:') === 0)
		{
			if (!function_exists('openssl_decrypt')) {
				return false;
			}
			$raw = base64_decode(substr($encoded, 4), true);
			if ($raw === false || strlen($raw) <= 28) {
				return false;
			}
			$iv    = substr($raw, 0, 12);
			$tag   = substr($raw, 12, 16);
			$enc   = substr($raw, 28);
			$plain = openssl_decrypt($enc, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
			return is_string($plain) ? $plain : false;
		}

		return false;
	}
}

