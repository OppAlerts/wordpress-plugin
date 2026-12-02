<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

################################################################################
class OppAlerts_Sync
{
	public const CRON_HOOK       = 'oppalerts_cron_sync';
	public const MAX_FREE_HOSTS  = 5;
	public const MAX_ITEMS_CACHE = 100;
	public const RETENTION_DAYS  = 7;

	private OppAlerts_Store $store;
	private OppAlerts_ApiClient $client;

	//============================================================================
	public function __construct(OppAlerts_Store $store, OppAlerts_ApiClient $client)
	{
		$this->store  = $store;
		$this->client = $client;
	}

	//----------------------------------------------------------------------------
	public function RegisterCron(): void
	{
		add_action(self::CRON_HOOK, [$this, 'Run']);
	}

	//----------------------------------------------------------------------------
	public function EnsureSchedule(): void
	{
		$settings = $this->store->GetSettings();
		$schedule = (string) ($settings['sync_schedule'] ?? 'weekly');

		$this->ClearSchedule();
		if ($schedule === 'manual') {
			return;
		}

		$hour   = max(0, min(23, (int) ($settings['cron_hour'] ?? 2)));
		$minute = max(0, min(59, (int) ($settings['cron_minute'] ?? 15)));

		$next = $this->nextOvernightTimestamp($hour, $minute);
		$rec  = $schedule === 'daily' ? 'daily' : 'weekly';
		wp_schedule_event($next, $rec, self::CRON_HOOK);
	}

	//----------------------------------------------------------------------------
	public function ClearSchedule(): void
	{
		wp_clear_scheduled_hook(self::CRON_HOOK);
	}

	//----------------------------------------------------------------------------
	public function Run(): array
	{
		$settings = $this->store->GetSettings();
		$notices  = [];
		$ok       = true;

		if (!$this->client->IsConnected())
		{
			$pr_ok = $this->syncFreePageRank($settings, $notices);
			$this->saveSyncMeta($pr_ok, $notices, []);
			return ['ok' => $pr_ok, 'notices' => $notices];
		}

		// 1. Account quota & campaigns list (0 index searches)
		$calls_left  = $this->client->Post('account/calls_left');
		$campaigns   = $this->fetchCampaigns();
		$campaign_id = (int) ($settings['campaign_id'] ?? 0);

		if ($campaign_id === 0 && !empty($campaigns)) {
			$campaign_id                = (int) ($campaigns[0]['id'] ?? 0);
			$settings['campaign_id']    = $campaign_id;
			$settings['campaign_label'] = (string) ($campaigns[0]['label'] ?? '');
			$this->store->SaveSettings($settings);
		}

		// 2. If user has no campaign yet, only sync custom PageRank domains
		if ($campaign_id === 0)
		{
			$pr_ok = $this->syncCustomPageRankAuth($settings, $notices);
			$this->saveSyncMeta($pr_ok, $notices, is_array($calls_left) ? $calls_left : []);
			return ['ok' => $pr_ok, 'notices' => $notices];
		}

		// 3. Zero-index-search baseline: dashboard, organizations, saved opps, link gap
		$dash = $this->client->Post('campaigns/dashboard', ['campaign' => $campaign_id]);
		if (is_array($dash)) {
			$this->store->Set(OppAlerts_Store::KEY_DASHBOARD, $dash);
		} else {
			$ok        = false;
			$notices[] = 'Dashboard sync failed: ' . $this->client->LastError();
		}

		$orgs       = $this->client->Post('campaigns/organizations', ['campaign' => $campaign_id]);
		$saved_opps = $this->client->Post(
			'campaigns/saved_opportunities',
			['campaign' => $campaign_id]
		);

		$featured_opp_id    = (int) ($settings['featured_opp_id'] ?? 0);
		$featured_opp_label = '';
		$opp_list           = $this->extractList($saved_opps, ['opportunities', 'saved_opportunities', 'results']);
		$found_featured     = false;
		foreach ($opp_list as $o) {
			if ((int) ($o['id'] ?? 0) === $featured_opp_id) {
				$featured_opp_label = (string) ($o['label'] ?? '');
				$found_featured     = true;
				break;
			}
		}
		if (!$found_featured && !empty($opp_list))
		{
			$pick = $opp_list[0];
			foreach ($opp_list as $o) {
				if (($o['state'] ?? '') === 'active' && ($o['search'] ?? '') === 'opportunity_type') {
					$pick = $o;
					break;
				}
			}
			$featured_opp_id             = (int) ($pick['id'] ?? 0);
			$featured_opp_label          = (string) ($pick['label'] ?? '');
			$settings['featured_opp_id'] = $featured_opp_id;
			$this->store->SaveSettings($settings);
		}

		// PageRank history: either from campaign dashboard or custom host list
		if (($settings['pr_domain_source'] ?? 'campaign') === 'custom') {
			$this->syncCustomPageRankAuth($settings, $notices);
		} elseif (is_array($dash) && !empty($dash['pr']) && is_array($dash['pr'])) {
			$this->store->Set(
				OppAlerts_Store::KEY_PAGERANK,
				$this->normalizeDashboardPageRank($dash['pr'])
			);
		}

		// Competitor Link Gaps (backlinks_link_gap — 0 index searches!)
		if (is_array($orgs)) {
			$this->syncLinkGap($orgs, $notices);
		}

		// 4. Sequential index searches (honoring Free 10/day quota & one_at_a_time)
		$index_left = $this->extractIndexCallsLeft($calls_left);
		if ($index_left !== -1 && $index_left < 2) {
			$notices[] = 'Skipped index searches today because daily index search quota is low.';
		} else {
			$this->syncBacklinks($campaign_id, $notices);
			$this->syncUnlinkedMentions($campaign_id, $notices);
			if ($featured_opp_id > 0) {
				$this->syncFeaturedOpportunity($campaign_id, $featured_opp_id, $featured_opp_label, $notices);
			}
		}

		$calls_after = $this->client->Post('account/calls_left');
		$this->saveSyncMeta(
			$ok,
			$notices,
			is_array($calls_after) ? $calls_after : (is_array($calls_left) ? $calls_left : []),
			$campaigns,
			$opp_list
		);

		return ['ok' => $ok, 'notices' => $notices];
	}

	//----------------------------------------------------------------------------
	public function FetchCampaignsList(): array
	{
		return $this->fetchCampaigns();
	}

	//----------------------------------------------------------------------------
	private function fetchCampaigns(): array
	{
		$res = $this->client->Post('campaigns/list');
		if (!is_array($res)) {
			return [];
		}
		return $this->extractList($res, ['campaigns', 'results']);
	}

	//----------------------------------------------------------------------------
	private function syncFreePageRank(array $settings, array &$notices): bool
	{
		$domains = array_slice(
			(array) ($settings['custom_pr_domains'] ?? []),
			0,
			self::MAX_FREE_HOSTS
		);
		if (empty($domains)) {
			$notices[] = 'Add at least one domain in Settings to track PageRank history.';
			return false;
		}

		$series = [];
		$count  = 0;
		foreach ($domains as $raw_host)
		{
			$host = $this->client->NormalizeHost((string) $raw_host);
			if ($host === '') {
				continue;
			}
			if ($count > 0) {
				sleep(1);
			}
			$count++;

			$data = $this->client->FetchFreePageRankHistory($host);
			if ($data === false) {
				$notices[] = $host . ': ' . $this->client->LastError();
				continue;
			}

			$months = [];
			foreach ((array) ($data['history'] ?? []) as $pt) {
				$d = (string) ($pt['date'] ?? '');
				if ($d === '') {
					continue;
				}
				$months[$d] = [
					'domain' => isset($pt['pr_domain']) ? (int) $pt['pr_domain'] : null,
					'host'   => isset($pt['pr_host']) ? (int) $pt['pr_host'] : null,
				];
			}
			$series[$host] = $months;
		}

		if (empty($series)) {
			return false;
		}

		return $this->store->Set(
			OppAlerts_Store::KEY_PAGERANK,
			[
				'source' => 'free_api',
				'series' => $series,
			]
		);
	}

	//----------------------------------------------------------------------------
	private function syncCustomPageRankAuth(array $settings, array &$notices): bool
	{
		$hosts = [];
		foreach ((array) ($settings['custom_pr_domains'] ?? []) as $raw) {
			$h = $this->client->NormalizeHost((string) $raw);
			if ($h !== '') {
				$hosts[] = $h;
			}
		}
		$hosts = array_values(array_unique(array_slice($hosts, 0, 20)));
		if (empty($hosts)) {
			return false;
		}

		$res = $this->client->Post(
			'linkgraph/history',
			[
				'hosts' => $hosts,
				'sort'  => 'as_sent',
			]
		);
		if (!is_array($res)) {
			$notices[] = 'PageRank history sync failed: ' . $this->client->LastError();
			return false;
		}

		$series = [];
		foreach ((array) ($res['results'] ?? []) as $entry)
		{
			$host = (string) ($entry['query'] ?? '');
			if ($host === '' || empty($entry['found'])) {
				continue;
			}
			$months = [];
			foreach ((array) ($entry['months'] ?? []) as $m) {
				$ym = (string) ($m['month'] ?? '');
				if ($ym === '') {
					continue;
				}
				$d_pr      = is_array($m['domain'] ?? null) ? ($m['domain']['pr'] ?? null) : null;
				$h_pr      = is_array($m['host'] ?? null) ? ($m['host']['pr'] ?? null) : null;
				$w_pr      = is_array($m['www'] ?? null) ? ($m['www']['pr'] ?? null) : null;
				$best_host = $w_pr !== null ? (int) $w_pr : ($h_pr !== null ? (int) $h_pr : null);
				$months[$ym] = [
					'domain' => $d_pr !== null ? (int) $d_pr : null,
					'host'   => $best_host,
				];
			}
			$series[$host] = $months;
		}

		return $this->store->Set(
			OppAlerts_Store::KEY_PAGERANK,
			[
				'source' => 'custom',
				'series' => $series,
			]
		);
	}

	//----------------------------------------------------------------------------
	private function normalizeDashboardPageRank(array $pr_map): array
	{
		$series = [];
		foreach ($pr_map as $host => $months_map)
		{
			if (!is_array($months_map)) {
				continue;
			}
			$months = [];
			foreach ($months_map as $ym => $vals) {
				if (!is_array($vals)) {
					continue;
				}
				$best_host = isset($vals['www']) && $vals['www'] !== null
					? (int) $vals['www']
					: (isset($vals['host']) && $vals['host'] !== null ? (int) $vals['host'] : null);
				$months[(string) $ym] = [
					'domain' => isset($vals['domain']) && $vals['domain'] !== null ? (int) $vals['domain'] : null,
					'host'   => $best_host,
				];
			}
			$series[(string) $host] = $months;
		}
		return [
			'source' => 'campaign',
			'series' => $series,
		];
	}

	//----------------------------------------------------------------------------
	private function syncLinkGap(array $orgs_response, array &$notices): void
	{
		$orgs        = $this->extractList($orgs_response, ['organizations', 'results']);
		$owned       = [];
		$competitors = [];

		foreach ($orgs as $org)
		{
			$rel   = (string) ($org['relationship'] ?? '');
			$hosts = (array) ($org['hosts'] ?? []);
			foreach ($hosts as $h) {
				$clean = $this->client->NormalizeHost((string) $h);
				if ($clean === '') {
					continue;
				}
				if ($rel === 'org_owned_brand') {
					$owned[] = $clean;
				} elseif ($rel === 'org_competitor') {
					$competitors[] = $clean;
				}
			}
		}

		$owned       = array_values(array_unique(array_slice($owned, 0, 10)));
		$competitors = array_values(array_unique(array_slice($competitors, 0, 10)));

		if (count($owned) < 1 || count($competitors) < 2) {
			$this->store->Set(OppAlerts_Store::KEY_LINK_GAP, ['sites' => [], 'note' => 'Add at least 2 competitors in OppAlerts to compute link gaps.']);
			return;
		}

		$res = $this->client->Post(
			'backlinks/link_gap',
			[
				'sites'         => $competitors,
				'exclude_sites' => $owned,
				'level'         => 'domain',
				'sort'          => 'pr',
				'results_limit' => 25,
			]
		);

		if (!is_array($res)) {
			$notices[] = 'Competitor Link Gap sync failed: ' . $this->client->LastError();
			return;
		}

		$flat = [];
		foreach ((array) ($res['groups'] ?? []) as $group) {
			foreach ((array) ($group['sites'] ?? []) as $site) {
				$flat[] = [
					'site'      => (string) ($site['site'] ?? ''),
					'pr'        => (int) ($site['pr'] ?? 0),
					'backlinks' => (int) ($site['backlinks'] ?? 0),
					'outbound'  => (int) ($site['outbound'] ?? 0),
					'links_to'  => array_values((array) ($site['links_to'] ?? [])),
				];
				if (count($flat) >= 25) {
					break 2;
				}
			}
		}

		$this->store->Set(OppAlerts_Store::KEY_LINK_GAP, ['sites' => $flat]);
	}

	//----------------------------------------------------------------------------
	private function syncBacklinks(int $campaign_id, array &$notices): void
	{
		$base = [
			'campaign'          => $campaign_id,
			'relationship'      => 'org_owned_brand',
			'similarity_target' => 'none',
			'sort'              => 'indexed',
			'results_limit'     => 25,
		];

		$endpoints = [
			'prospects' => ['ep' => 'prospects/brand_links', 'date_key' => 'indexed_days'],
			'news'      => ['ep' => 'news/brand_links', 'date_key' => 'published_days'],
		];

		$incoming = [];
		foreach ($endpoints as $idx => $cfg)
		{
			$params                   = $base;
			$params[$cfg['date_key']] = self::RETENTION_DAYS;
			$res                      = $this->client->Post($cfg['ep'], $params);
			if (!is_array($res)) {
				$notices[] = 'Backlinks (' . $idx . '): ' . $this->client->LastError();
				continue;
			}
			foreach ((array) ($res['results'] ?? []) as $row) {
				$incoming[] = $this->projectResultRow($row, $idx, 'backlink');
			}
		}

		$this->mergeRollingItems(OppAlerts_Store::KEY_BACKLINKS, $incoming);
	}

	//----------------------------------------------------------------------------
	private function syncUnlinkedMentions(int $campaign_id, array &$notices): void
	{
		$base = [
			'campaign'          => $campaign_id,
			'relationship'      => 'org_owned_brand',
			'similarity_target' => 'none',
			'sort'              => 'indexed',
			'results_limit'     => 25,
		];

		$endpoints = [
			'prospects' => ['ep' => 'prospects/unlinked_brand_mentions', 'date_key' => 'indexed_days'],
			'news'      => ['ep' => 'news/unlinked_brand_mentions', 'date_key' => 'published_days'],
		];

		$incoming = [];
		foreach ($endpoints as $idx => $cfg)
		{
			$params                   = $base;
			$params[$cfg['date_key']] = self::RETENTION_DAYS;
			$res                      = $this->client->Post($cfg['ep'], $params);
			if (!is_array($res)) {
				$notices[] = 'Unlinked mentions (' . $idx . '): ' . $this->client->LastError();
				continue;
			}
			foreach ((array) ($res['results'] ?? []) as $row) {
				$incoming[] = $this->projectResultRow($row, $idx, 'unlinked');
			}
		}

		$this->mergeRollingItems(OppAlerts_Store::KEY_UNLINKED, $incoming);
	}

	//----------------------------------------------------------------------------
	private function syncFeaturedOpportunity(
		int $campaign_id,
		int $opp_id,
		string $opp_label,
		array &$notices
	): void
	{
		$date_to   = gmdate('Y-m-d');
		$date_from = gmdate('Y-m-d', time() - (self::RETENTION_DAYS - 1) * 86400);
		$params    = [
			'campaign'      => $campaign_id,
			'opportunity'   => $opp_id,
			'date_from'     => $date_from,
			'date_to'       => $date_to,
			'results_limit' => 25,
		];

		$incoming = [];
		foreach (['prospects' => 'prospects/opportunities', 'news' => 'news/opportunities'] as $idx => $ep)
		{
			$res = $this->client->Post($ep, $params);
			if (!is_array($res)) {
				$notices[] = 'Opportunities (' . $idx . '): ' . $this->client->LastError();
				continue;
			}
			foreach ((array) ($res['results'] ?? []) as $row) {
				$item              = $this->projectResultRow($row, $idx, 'prospect');
				$item['opp_id']    = $opp_id;
				$item['opp_label'] = $opp_label;
				$incoming[]        = $item;
			}
		}

		$this->mergeRollingItems(OppAlerts_Store::KEY_PROSPECTS, $incoming);
	}

	//----------------------------------------------------------------------------
	private function projectResultRow(array $row, string $index, string $kind): array
	{
		$page    = is_array($row['page'] ?? null) ? $row['page'] : [];
		$meta    = is_array($page['meta'] ?? null) ? $page['meta'] : [];
		$secs    = is_array($page['sections'] ?? null) ? $page['sections'] : [];
		$snippet = (string) ($page['snippet'] ?? '');
		if (strlen($snippet) > 220) {
			$snippet = substr($snippet, 0, 217) . '...';
		}

		$has_email        = false;
		$has_contact_page = !empty($meta['contact']);
		$link_rel         = 'followed';
		$target_path      = '';

		foreach (['article', 'nav', 'comments'] as $sec_name)
		{
			$sec = is_array($secs[$sec_name] ?? null) ? $secs[$sec_name] : [];
			if (!empty($sec['emails'])) {
				$has_email = true;
			}
			if ($kind === 'backlink' && $target_path === '') {
				foreach ((array) ($sec['links'] ?? []) as $lnk) {
					$rel_org = (string) ($lnk['org']['relationship'] ?? '');
					if ($rel_org !== 'org_owned_brand') {
						continue;
					}
					$rels = array_map('strtolower', (array) ($lnk['rel'] ?? []));
					if (in_array('sponsored', $rels, true)) {
						$link_rel = 'sponsored';
					} elseif (in_array('ugc', $rels, true)) {
						$link_rel = 'ugc';
					} elseif (in_array('nofollow', $rels, true)) {
						$link_rel = 'nofollow';
					} else {
						$link_rel = 'followed';
					}
					$path        = wp_parse_url((string) ($lnk['url'] ?? ''), PHP_URL_PATH);
					$target_path = is_string($path) && $path !== '' ? $path : '/';
					break;
				}
			}
		}

		$found_at = (string) ($row['indexed_at'] ?? '');
		if ($found_at === '') {
			$found_at = (string) ($row['published_at'] ?? gmdate('c'));
		}

		return [
			'id'               => (string) ($row['id'] ?? ''),
			'index'            => $index,
			'url'              => (string) ($row['url'] ?? ''),
			'host'             => (string) ($row['host'] ?? ''),
			'document_type'    => (string) ($row['document_type'] ?? 'page'),
			'title'            => (string) ($page['title'] ?? ($row['host'] ?? '')),
			'snippet'          => $snippet,
			'pr_domain'        => (int) ($row['pr_domain'] ?? 0),
			'pr_host'          => (int) ($row['pr_host'] ?? 0),
			'found_at'         => $found_at,
			'has_email'        => $has_email,
			'has_contact_page' => $has_contact_page,
			'link_rel'         => $link_rel,
			'target_path'      => $target_path,
		];
	}

	//----------------------------------------------------------------------------
	private function mergeRollingItems(string $store_key, array $incoming): void
	{
		$existing = $this->store->Get($store_key);
		$by_key   = [];
		$cutoff   = time() - (self::RETENTION_DAYS * 86400);

		$all = array_merge(
			is_array($existing) ? (array) ($existing['items'] ?? []) : [],
			$incoming
		);

		foreach ($all as $item)
		{
			if (!is_array($item)) {
				continue;
			}
			$ts = strtotime((string) ($item['found_at'] ?? ''));
			if ($ts !== false && $ts < $cutoff) {
				continue;
			}
			$dedupe          = ($item['index'] ?? '') . ':' . ($item['id'] ?? ($item['url'] ?? ''));
			$by_key[$dedupe] = $item;
		}

		$items = array_values($by_key);
		usort(
			$items,
			static function (array $a, array $b): int
			{
				$pr_cmp = ((int) ($b['pr_domain'] ?? 0)) <=> ((int) ($a['pr_domain'] ?? 0));
				if ($pr_cmp !== 0) {
					return $pr_cmp;
				}
				return strcmp((string) ($b['found_at'] ?? ''), (string) ($a['found_at'] ?? ''));
			}
		);

		$items = array_slice($items, 0, self::MAX_ITEMS_CACHE);
		$this->store->Set($store_key, ['items' => $items]);
	}

	//----------------------------------------------------------------------------
	private function saveSyncMeta(
		bool $ok,
		array $notices,
		array $calls_left,
		array $campaigns = [],
		array $saved_opps = []
	): void
	{
		$prev = $this->store->Get(OppAlerts_Store::KEY_SYNC_META);
		$meta = [
			'last_sync_at' => time(),
			'ok'           => $ok,
			'notices'      => array_slice($notices, 0, 10),
			'calls_left'   => $calls_left,
			'campaigns'    => !empty($campaigns) ? $campaigns : (is_array($prev) ? (array) ($prev['campaigns'] ?? []) : []),
			'saved_opps'   => !empty($saved_opps) ? $saved_opps : (is_array($prev) ? (array) ($prev['saved_opps'] ?? []) : []),
		];
		$this->store->Set(OppAlerts_Store::KEY_SYNC_META, $meta);
	}

	//----------------------------------------------------------------------------
	/** @param mixed $data */
	private function extractList($data, array $keys): array
	{
		if (!is_array($data)) {
			return [];
		}
		foreach ($keys as $k) {
			if (isset($data[$k]) && is_array($data[$k])) {
				return $data[$k];
			}
		}
		return array_values($data) === $data ? $data : [];
	}

	//----------------------------------------------------------------------------
	/** @param mixed $calls_left */
	private function extractIndexCallsLeft($calls_left): int
	{
		if (!is_array($calls_left)) {
			return -1;
		}
		if (isset($calls_left['index_searches']['left'])) {
			return (int) $calls_left['index_searches']['left'];
		}
		if (isset($calls_left['index_searches_left'])) {
			return (int) $calls_left['index_searches_left'];
		}
		return -1;
	}

	//----------------------------------------------------------------------------
	private function nextOvernightTimestamp(int $hour, int $minute): int
	{
		$tz  = wp_timezone();
		$now = new DateTimeImmutable('now', $tz);
		$run = $now->setTime($hour, $minute, 0);
		if ($run <= $now) {
			$run = $run->modify('+1 day');
		}
		return $run->getTimestamp();
	}
}
