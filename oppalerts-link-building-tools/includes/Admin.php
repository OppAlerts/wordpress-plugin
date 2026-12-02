<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

################################################################################
class OppAlerts_Admin
{
	public const SLUG_OVERVIEW  = 'oppalerts';
	public const SLUG_PROSPECTS = 'oppalerts-prospects';
	public const SLUG_SETTINGS  = 'oppalerts-settings';

	public const URL_CAMPAIGN_EDIT = 'https://oppalerts.com/app/campaign/edit';
	public const URL_CAMPAIGN_NEW  = 'https://oppalerts.com/app/campaign/new';
	public const URL_BRAND_LINKS   = 'https://oppalerts.com/app/visibility/brand_links';
	public const URL_UNLINKED      = 'https://oppalerts.com/app/opportunities/brand_unlinked';
	public const URL_LINK_GAP      = 'https://oppalerts.com/app/opportunities/backlinks_link_gap';
	public const URL_ADV_SEARCH    = 'https://oppalerts.com/app/opportunities/advanced_search';
	public const URL_SITE_INFO     = 'https://oppalerts.com/app/siteinfo/site';
	public const URL_API_TOKENS    = 'https://oppalerts.com/app/account/api_tokens';
	public const URL_FREE_ACCOUNT  = 'https://oppalerts.com/free-account';

	private OppAlerts_Store $store;
	private OppAlerts_ApiClient $client;
	private OppAlerts_Sync $sync;

	//============================================================================
	public function __construct(
		OppAlerts_Store $store,
		OppAlerts_ApiClient $client,
		OppAlerts_Sync $sync
	)
	{
		$this->store  = $store;
		$this->client = $client;
		$this->sync   = $sync;
	}

	//----------------------------------------------------------------------------
	public function Register(): void
	{
		add_action('admin_menu', [$this, 'RegisterMenus']);
		add_action('admin_enqueue_scripts', [$this, 'EnqueueAssets']);
		add_action('admin_init', [$this, 'HandleActions']);
		add_action('wp_dashboard_setup', [$this, 'RegisterDashboardWidgets']);
	}

	//----------------------------------------------------------------------------
	public function RegisterMenus(): void
	{
		add_menu_page(
			'OppAlerts Link Building Tools',
			'OppAlerts',
			'manage_options',
			self::SLUG_OVERVIEW,
			[$this, 'RenderOverview'],
			$this->menuIconUri(),
			58
		);
		add_submenu_page(
			self::SLUG_OVERVIEW,
			'OppAlerts Overview',
			'Overview',
			'manage_options',
			self::SLUG_OVERVIEW,
			[$this, 'RenderOverview']
		);
		add_submenu_page(
			self::SLUG_OVERVIEW,
			'Link Prospects & Mentions',
			'Link Prospects',
			'manage_options',
			self::SLUG_PROSPECTS,
			[$this, 'RenderProspects']
		);
		add_submenu_page(
			self::SLUG_OVERVIEW,
			'OppAlerts Settings',
			'Settings',
			'manage_options',
			self::SLUG_SETTINGS,
			[$this, 'RenderSettings']
		);
	}

	//----------------------------------------------------------------------------
	public function EnqueueAssets(string $hook): void
	{
		$allowed = [
			'index.php',
			'toplevel_page_' . self::SLUG_OVERVIEW,
			'oppalerts_page_' . self::SLUG_PROSPECTS,
			'oppalerts_page_' . self::SLUG_SETTINGS,
		];
		if (!in_array($hook, $allowed, true)) {
			return;
		}
		wp_enqueue_style(
			'oppalerts-admin',
			OPPALERTS_PLUGIN_URL . 'assets/admin.css',
			[],
			OPPALERTS_VERSION
		);
		wp_enqueue_script(
			'oppalerts-admin',
			OPPALERTS_PLUGIN_URL . 'assets/admin.js',
			[],
			OPPALERTS_VERSION,
			true
		);
	}

	//----------------------------------------------------------------------------
	public function RegisterDashboardWidgets(): void
	{
		if (!current_user_can('manage_options')) {
			return;
		}
		$settings = $this->store->GetSettings();

		if (!empty($settings['widget_pagerank'])) {
			wp_add_dashboard_widget(
				'oppalerts_widget_pagerank',
				'OppAlerts: PageRank History',
				[$this, 'RenderWidgetPageRank']
			);
		}
		if (!empty($settings['widget_opportunities'])) {
			wp_add_dashboard_widget(
				'oppalerts_widget_opportunities',
				'OppAlerts: Link Prospects & Mentions',
				[$this, 'RenderWidgetOpportunities']
			);
		}
	}

	//----------------------------------------------------------------------------
	public function HandleActions(): void
	{
		if (!current_user_can('manage_options')) {
			return;
		}

		// OAuth callback (GET)
		if (
			isset($_GET['page'], $_GET['oa_oauth']) &&
			$_GET['page'] === self::SLUG_SETTINGS
		)
		{
			$code  = sanitize_text_field(wp_unslash((string) ($_GET['code'] ?? '')));
			$state = sanitize_text_field(wp_unslash((string) ($_GET['state'] ?? '')));
			$err   = sanitize_text_field(wp_unslash((string) ($_GET['error'] ?? '')));

			if ($err !== '') {
				$this->redirectNotice(self::SLUG_SETTINGS, 'error', 'OAuth sign-in cancelled: ' . $err);
			}
			if ($code !== '' && $state !== '') {
				if ($this->client->FinishOAuth($code, $state)) {
					$this->sync->Run();
					$this->redirectNotice(self::SLUG_SETTINGS, 'ok', 'Connected to OppAlerts and synced your data.');
				}
				$this->redirectNotice(self::SLUG_SETTINGS, 'error', $this->client->LastError());
			}
		}

		// POST actions
		if (empty($_POST['oppalerts_action'])) {
			return;
		}

		$action = sanitize_key((string) wp_unslash($_POST['oppalerts_action']));
		check_admin_referer('oppalerts_action_' . $action);

		$return_page = sanitize_key((string) wp_unslash($_POST['return_page'] ?? self::SLUG_SETTINGS));
		if (!in_array($return_page, ['dashboard', self::SLUG_OVERVIEW, self::SLUG_PROSPECTS, self::SLUG_SETTINGS], true)) {
			$return_page = self::SLUG_SETTINGS;
		}

		if ($action === 'start_oauth') {
			$redirect = admin_url('admin.php?page=' . self::SLUG_SETTINGS . '&oa_oauth=1');
			$auth_url = $this->client->StartOAuth($redirect);
			if ($auth_url === false) {
				$this->redirectNotice(self::SLUG_SETTINGS, 'error', $this->client->LastError());
			}
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			wp_redirect($auth_url);
			exit;
		}

		if ($action === 'disconnect') {
			$this->store->ClearAuth();
			$this->store->ClearCache();
			$this->redirectNotice(self::SLUG_SETTINGS, 'ok', 'Disconnected from OppAlerts and cleared cached data.');
		}

		if ($action === 'sync_now') {
			$res = $this->sync->Run();
			$msg = $res['ok'] ? 'Sync completed.' : 'Sync finished with notices.';
			if (!empty($res['notices'])) {
				$msg .= ' ' . implode(' ', $res['notices']);
			}
			$this->redirectNotice($return_page, $res['ok'] ? 'ok' : 'error', $msg);
		}

		if ($action === 'clear_cache') {
			$this->store->ClearCache();
			$this->redirectNotice(self::SLUG_SETTINGS, 'ok', 'Cached data cleared.');
		}

		if ($action === 'save_settings')
		{
			$settings         = $this->store->GetSettings();
			$campaign_changed = false;
			$data_changed     = false;

			if (isset($_POST['campaign_id'])) {
				$new_cid = (int) $_POST['campaign_id'];
				if ($new_cid !== (int) $settings['campaign_id']) {
					$settings['campaign_id']     = $new_cid;
					$settings['featured_opp_id'] = 0;
					$campaign_changed            = true;
					$data_changed                = true;
					foreach (
						[
							OppAlerts_Store::KEY_DASHBOARD,
							OppAlerts_Store::KEY_PAGERANK,
							OppAlerts_Store::KEY_LINK_GAP,
							OppAlerts_Store::KEY_BACKLINKS,
							OppAlerts_Store::KEY_UNLINKED,
							OppAlerts_Store::KEY_PROSPECTS,
						] as $k
					) {
						$this->store->Delete($k);
					}
				}
			}
			if (!$campaign_changed && isset($_POST['featured_opp_id'])) {
				$new_opp = (int) $_POST['featured_opp_id'];
				if ($new_opp !== (int) $settings['featured_opp_id']) {
					$settings['featured_opp_id'] = $new_opp;
					$this->store->Delete(OppAlerts_Store::KEY_PROSPECTS);
					$data_changed = true;
				}
			}

			$pr_src = sanitize_key((string) wp_unslash($_POST['pr_domain_source'] ?? $settings['pr_domain_source']));
			$pr_src = $pr_src === 'custom' ? 'custom' : 'campaign';
			if ($pr_src !== (string) $settings['pr_domain_source']) {
				$settings['pr_domain_source'] = $pr_src;
				$data_changed                 = true;
			}

			if (isset($_POST['custom_pr_domains'])) {
				$raw_text  = sanitize_textarea_field(wp_unslash((string) $_POST['custom_pr_domains']));
				$raw_lines = explode("\n", $raw_text);
				$clean     = [];
				foreach ($raw_lines as $line) {
					$h = $this->client->NormalizeHost($line);
					if ($h !== '') {
						$clean[] = $h;
					}
				}
				$clean = array_values(array_unique(array_slice($clean, 0, 20)));
				if ($clean !== (array) $settings['custom_pr_domains']) {
					$settings['custom_pr_domains'] = $clean;
					$data_changed                  = true;
				}
			}

			$sched = sanitize_key((string) wp_unslash($_POST['sync_schedule'] ?? 'weekly'));
			$settings['sync_schedule']        = in_array($sched, ['daily', 'weekly', 'manual'], true) ? $sched : 'weekly';
			$settings['widget_pagerank']      = !empty($_POST['widget_pagerank']);
			$settings['widget_opportunities'] = !empty($_POST['widget_opportunities']);

			$this->store->SaveSettings($settings);
			$this->sync->EnsureSchedule();

			if ($data_changed) {
				$res = $this->sync->Run();
				$msg = $res['ok'] ? 'Settings saved and data synced.' : 'Settings saved (sync had notices).';
				if (!empty($res['notices'])) {
					$msg .= ' ' . implode(' ', $res['notices']);
				}
				$this->redirectNotice(self::SLUG_SETTINGS, $res['ok'] ? 'ok' : 'error', $msg);
			}
			$this->redirectNotice(self::SLUG_SETTINGS, 'ok', 'Settings saved.');
		}
	}

	//----------------------------------------------------------------------------
	public function RenderOverview(): void
	{
		$settings     = $this->store->GetSettings();
		$connected    = $this->client->IsConnected();
		$cid          = (int) ($settings['campaign_id'] ?? 0);
		$dash         = $this->store->Get(OppAlerts_Store::KEY_DASHBOARD);
		$pr           = $this->store->Get(OppAlerts_Store::KEY_PAGERANK);
		$meta         = $this->store->Get(OppAlerts_Store::KEY_SYNC_META);
		$backlinks    = $this->getItems(OppAlerts_Store::KEY_BACKLINKS);
		$unlinked     = $this->getItems(OppAlerts_Store::KEY_UNLINKED);
		$gap_data     = $this->store->Get(OppAlerts_Store::KEY_LINK_GAP);
		$gaps         = is_array($gap_data) ? (array) ($gap_data['sites'] ?? []) : [];
		$series       = is_array($pr) ? (array) ($pr['series'] ?? []) : [];
		$latest_pr    = $this->latestPrimaryScore($series);
		$last_sync    = $this->formatLastSync($meta);
		$settings_url = admin_url('admin.php?page=' . self::SLUG_SETTINGS);
		$prosp_url    = admin_url('admin.php?page=' . self::SLUG_PROSPECTS);

		echo '<div class="wrap oa-wrap">';
		$this->renderFlashNotice();
		echo '<div class="oa-page-head">';
		echo '<div class="oa-page-title"><span class="oa-logo-badge">OA</span><div>';
		echo '<h1>OppAlerts Link Building Tools</h1>';
		echo '<span class="oa-muted">Link building tools for AI search visibility and SEO</span>';
		echo '</div></div>';
		echo '<div class="oa-head-controls">';
		if ($connected && $cid > 0) {
			echo '<a class="oa-btn" href="' . esc_url($this->appUrl(self::URL_CAMPAIGN_EDIT, $cid)) . '" target="_blank" rel="noopener">Open in OppAlerts &#8599;</a>';
		} elseif ($connected) {
			echo '<a class="oa-btn" href="' . esc_url(self::URL_CAMPAIGN_NEW) . '" target="_blank" rel="noopener">Create a campaign &#8599;</a>';
		}
		echo '</div></div>';

		if (!$connected) {
			echo '<section class="oa-upsell"><div>';
			echo '<h2>Get More Data, Free <span class="oa-muted" style="font-size:12px;font-weight:500">* No credit card required</span></h2>';
			echo '<p>You are in Free PageRank mode. Connect a free OppAlerts account to sync new backlinks, unlinked brand mentions, link prospects, and competitor link gaps.</p>';
			echo '</div><div class="oa-upsell-actions">';
			echo '<a class="oa-btn" href="' . esc_url(self::URL_FREE_ACCOUNT) . '" target="_blank" rel="noopener">Create free account &#8599;</a>';
			$this->renderSignInButton();
			echo '</div></section>';
		} elseif ($cid === 0) {
			echo '<section class="oa-upsell"><div>';
			echo '<h2>Create a campaign to sync link prospects &amp; competitors</h2>';
			echo '<p>Your OppAlerts account is connected, but no campaign was found yet. Create a campaign in OppAlerts, then click Sync now.</p>';
			echo '</div><div class="oa-upsell-actions">';
			echo '<a class="oa-btn" href="' . esc_url(self::URL_CAMPAIGN_NEW) . '" target="_blank" rel="noopener">Create a campaign in OppAlerts &#8599;</a>';
			echo '</div></section>';
		} else {
			echo '<section class="oa-kpi-grid">';
			echo '<div class="oa-kpi"><div class="oa-kpi-label">Domain PageRank</div><div class="oa-kpi-val">' . esc_html($latest_pr['domain']) . '</div><div class="oa-kpi-sub">Host: ' . esc_html($latest_pr['host']) . ' &middot; Common Crawl</div></div>';
			echo '<div class="oa-kpi"><div class="oa-kpi-label">New Backlinks (7d)</div><div class="oa-kpi-val">' . esc_html((string) count($backlinks)) . '</div><div class="oa-kpi-sub"><a href="' . esc_url($prosp_url) . '">View backlinks &rarr;</a></div></div>';
			echo '<div class="oa-kpi"><div class="oa-kpi-label">Unlinked Mentions (7d)</div><div class="oa-kpi-val">' . esc_html((string) count($unlinked)) . '</div><div class="oa-kpi-sub"><a href="' . esc_url($prosp_url) . '">View mentions &rarr;</a></div></div>';
			echo '<div class="oa-kpi"><div class="oa-kpi-label">Competitor Link Gaps</div><div class="oa-kpi-val">' . esc_html((string) count($gaps)) . '</div><div class="oa-kpi-sub"><a href="' . esc_url($prosp_url) . '">View link gaps &rarr;</a></div></div>';
			echo '</section>';
		}

		// PageRank History Card
		echo '<section class="oa-card">';
		echo '<div class="oa-card-head"><h2>PageRank History</h2>';
		echo '<a class="oa-btn secondary small" href="' . esc_url($settings_url) . '">Edit tracked domains</a></div>';
		echo '<div class="oa-card-body">';
		$this->renderLegend($series);
		echo '<div class="oa-chart-box"><div class="oa-pr-chart" data-compact="false" data-readout="oa-ov-readout" data-series="' . esc_attr((string) wp_json_encode($series)) . '"></div></div>';
		echo '<p class="oa-chart-readout" id="oa-ov-readout"></p>';
		echo '</div>';
		echo '<div class="oa-card-foot"><span style="display:inline-flex;align-items:center;gap:10px">';
		$this->renderSyncButton(self::SLUG_OVERVIEW, true, 'Refresh');
		echo '<span>OppAlerts PageRank (0&ndash;100) &middot; Common Crawl web graph</span></span><span>Last synced: <strong>' . esc_html($last_sync) . '</strong></span></div>';
		echo '</section>';

		// Saved Opportunities breakdown from campaigns_dashboard (0 index searches)
		if ($connected && $cid > 0 && is_array($dash) && !empty($dash['opportunities']))
		{
			echo '<section class="oa-card">';
			echo '<div class="oa-card-head"><h2>Saved Opportunities &mdash; Recent Counts</h2>';
			echo '<a class="oa-btn secondary small" href="' . esc_url($prosp_url) . '">Browse prospects &rarr;</a></div>';
			echo '<div class="oa-card-body flush"><table class="oa-table"><thead><tr><th>Saved Opportunity</th><th>Prospect Index</th><th>News Index</th><th style="text-align:right">Action</th></tr></thead><tbody>';
			foreach ((array) $dash['opportunities'] as $opp) {
				$n_sum = 0;
				$p_sum = 0;
				foreach ((array) ($opp['counts'] ?? []) as $day_c) {
					$n_sum += (int) ($day_c['news'] ?? 0);
					$p_sum += (int) ($day_c['prospects'] ?? 0);
				}
				echo '<tr>';
				echo '<td><span class="oa-item-title">' . esc_html((string) ($opp['label'] ?? 'Opportunity')) . '</span></td>';
				echo '<td class="oa-num">' . esc_html((string) $p_sum) . '</td>';
				echo '<td class="oa-num">' . esc_html((string) $n_sum) . '</td>';
				echo '<td style="text-align:right"><a class="oa-btn secondary small" href="' . esc_url($this->appUrl(self::URL_CAMPAIGN_EDIT, $cid)) . '" target="_blank" rel="noopener">Open in OppAlerts &#8599;</a></td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
			echo '<div class="oa-card-foot"><span>Counts come from your campaign dashboard (0 index searches used).</span><a href="' . esc_url($this->appUrl(self::URL_CAMPAIGN_EDIT, $cid)) . '" target="_blank" rel="noopener">Manage campaign &#8599;</a></div>';
			echo '</section>';
		}

		echo '<div class="oa-notice"><span><strong>Steady-state sync:</strong> Dashboard metrics and PageRank replace in place; Backlinks, Mentions, and Prospects keep a rolling 7-day cache in <code>' . esc_html($this->store->TableName()) . '</code>.</span><a href="' . esc_url($settings_url) . '">Sync &amp; cache settings</a></div>';
		echo '</div>';
	}

	//----------------------------------------------------------------------------
	public function RenderProspects(): void
	{
		$settings     = $this->store->GetSettings();
		$connected    = $this->client->IsConnected();
		$cid          = (int) ($settings['campaign_id'] ?? 0);
		$meta         = $this->store->Get(OppAlerts_Store::KEY_SYNC_META);
		$backlinks    = $this->getItems(OppAlerts_Store::KEY_BACKLINKS);
		$unlinked     = $this->getItems(OppAlerts_Store::KEY_UNLINKED);
		$prospects    = $this->getItems(OppAlerts_Store::KEY_PROSPECTS);
		$gap_data     = $this->store->Get(OppAlerts_Store::KEY_LINK_GAP);
		$gaps         = is_array($gap_data) ? (array) ($gap_data['sites'] ?? []) : [];
		$settings_url = admin_url('admin.php?page=' . self::SLUG_SETTINGS);

		echo '<div class="wrap oa-wrap oa-tab-scope">';
		$this->renderFlashNotice();
		echo '<div class="oa-page-head">';
		echo '<div class="oa-page-title"><span class="oa-logo-badge">OA</span><div>';
		echo '<h1>Link Prospects &amp; Brand Monitoring</h1>';
		echo '<span class="oa-muted">Rolling 7-day cache &middot; Last synced: ' . esc_html($this->formatLastSync($meta)) . '</span>';
		echo '</div></div>';
		echo '<div class="oa-head-controls">';
		if ($connected && $cid > 0) {
			$this->renderSyncButton(self::SLUG_PROSPECTS);
			echo '<a class="oa-btn" href="' . esc_url($this->appUrl(self::URL_ADV_SEARCH, $cid)) . '" target="_blank" rel="noopener">Advanced search in OppAlerts &#8599;</a>';
		}
		echo '</div></div>';

		if (!$connected) {
			echo '<section class="oa-upsell"><div><h2>Sign in to bring link prospects into WordPress</h2><p>Connect a free OppAlerts account to view new backlinks, unlinked brand mentions, link prospects, and competitor link gaps.</p></div><div class="oa-upsell-actions"><a class="oa-btn" href="' . esc_url(self::URL_FREE_ACCOUNT) . '" target="_blank" rel="noopener">Create free account &#8599;</a>';
			$this->renderSignInButton();
			echo '</div></section></div>';
			return;
		}
		if ($cid === 0) {
			echo '<section class="oa-upsell"><div><h2>No campaign found in your OppAlerts account</h2><p>Create a campaign in OppAlerts with your business domains and competitors, then return here and click Sync now.</p></div><div class="oa-upsell-actions"><a class="oa-btn" href="' . esc_url(self::URL_CAMPAIGN_NEW) . '" target="_blank" rel="noopener">Create a campaign &#8599;</a><a class="oa-btn secondary" href="' . esc_url($settings_url) . '">Settings</a></div></section></div>';
			return;
		}

		echo '<div class="oa-tabs" data-tab-group>';
		echo '<button type="button" class="oa-tab active" data-tab-target="t-backlinks">New Backlinks <span class="count">' . esc_html((string) count($backlinks)) . '</span></button>';
		echo '<button type="button" class="oa-tab" data-tab-target="t-unlinked">Unlinked Mentions <span class="count">' . esc_html((string) count($unlinked)) . '</span></button>';
		echo '<button type="button" class="oa-tab" data-tab-target="t-prospects">Link Prospects <span class="count">' . esc_html((string) count($prospects)) . '</span></button>';
		echo '<button type="button" class="oa-tab" data-tab-target="t-gaps">Competitor Link Gaps <span class="count">' . esc_html((string) count($gaps)) . '</span></button>';
		echo '</div>';

		// Tab 1: New Backlinks
		echo '<section class="oa-card" data-tab-panel="t-backlinks"><div class="oa-card-body flush">';
		if (empty($backlinks)) {
			echo '<p class="oa-muted" style="padding:16px">No new backlinks cached from the last 7 days.</p>';
		} else {
			echo '<table class="oa-table"><thead><tr><th>Linking Page</th><th>PageRank</th><th>Link Type</th><th>Index</th><th style="text-align:right">Action</th></tr></thead><tbody>';
			foreach ($backlinks as $item) {
				$rel = (string) ($item['link_rel'] ?? 'followed');
				echo '<tr><td><a class="oa-item-title" href="' . esc_url((string) $item['url']) . '" target="_blank" rel="noopener">' . esc_html((string) $item['title']) . '</a>';
				echo '<span class="oa-item-meta">' . esc_html((string) $item['host']) . ($item['target_path'] !== '' ? ' &rarr; <code>' . esc_html((string) $item['target_path']) . '</code>' : '') . '</span></td>';
				echo '<td><span class="oa-badge pr">' . esc_html((string) $item['pr_domain']) . '</span></td>';
				echo '<td><span class="oa-badge ' . esc_attr($rel) . '">' . esc_html($rel) . '</span></td>';
				echo '<td><span class="oa-badge ' . esc_attr((string) $item['index']) . '">' . esc_html(ucfirst((string) $item['index'])) . '</span></td>';
				echo '<td style="text-align:right"><a class="oa-btn secondary small" href="' . esc_url((string) $item['url']) . '" target="_blank" rel="noopener">Visit &#8599;</a></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div><div class="oa-card-foot"><span>Rolling 7-day cache</span><a href="' . esc_url($this->appUrl(self::URL_BRAND_LINKS, $cid)) . '" target="_blank" rel="noopener">Open Brand Links in OppAlerts &#8599;</a></div></section>';

		// Tab 2: Unlinked Mentions
		echo '<section class="oa-card" data-tab-panel="t-unlinked" hidden><div class="oa-card-body flush">';
		if (empty($unlinked)) {
			echo '<p class="oa-muted" style="padding:16px">No unlinked brand mentions cached from the last 7 days.</p>';
		} else {
			echo '<table class="oa-table"><thead><tr><th>Mentioning Page</th><th>PageRank</th><th>Index</th><th style="text-align:right">Action</th></tr></thead><tbody>';
			foreach ($unlinked as $item) {
				echo '<tr><td><a class="oa-item-title" href="' . esc_url((string) $item['url']) . '" target="_blank" rel="noopener">' . esc_html((string) $item['title']) . '</a>';
				echo '<span class="oa-item-meta">' . esc_html((string) $item['host']);
				if (!empty($item['has_email'])) {
					echo ' &middot; <span class="oa-badge type">Email found</span>';
				} elseif (!empty($item['has_contact_page'])) {
					echo ' &middot; <span class="oa-badge type">Contact page</span>';
				}
				echo '</span>';
				if (!empty($item['snippet'])) {
					echo '<div class="oa-snippet">' . esc_html((string) $item['snippet']) . '</div>';
				}
				echo '</td><td><span class="oa-badge pr">' . esc_html((string) $item['pr_domain']) . '</span></td>';
				echo '<td><span class="oa-badge ' . esc_attr((string) $item['index']) . '">' . esc_html(ucfirst((string) $item['index'])) . '</span></td>';
				echo '<td style="text-align:right"><a class="oa-btn secondary small" href="' . esc_url(self::URL_SITE_INFO) . '" target="_blank" rel="noopener">Site contacts &#8599;</a></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div><div class="oa-card-foot"><span>Pages naming your brand without linking to your site</span><a href="' . esc_url($this->appUrl(self::URL_UNLINKED, $cid)) . '" target="_blank" rel="noopener">Open Unlinked Mentions in OppAlerts &#8599;</a></div></section>';

		// Tab 3: Link Prospects
		echo '<section class="oa-card" data-tab-panel="t-prospects" hidden><div class="oa-card-body">';
		echo '<div class="oa-toolbar"><div class="oa-toolbar-group"><select id="oa-filter-index"><option value="all">Both indexes (Prospect &amp; News)</option><option value="prospects">Prospect Index only</option><option value="news">News Index only</option></select></div><span class="oa-muted">Sorted by Domain PageRank</span></div>';
		if (empty($prospects)) {
			echo '<p class="oa-muted">No link prospects cached for the featured saved opportunity in the last 7 days.</p>';
		} else {
			echo '<table class="oa-table"><thead><tr><th>Page &amp; Domain</th><th>PageRank</th><th>Opportunity / Index</th><th style="text-align:right">Actions</th></tr></thead><tbody id="oa-prospects-tbody">';
			foreach ($prospects as $item) {
				echo '<tr data-index="' . esc_attr((string) $item['index']) . '">';
				echo '<td><a class="oa-item-title" href="' . esc_url((string) $item['url']) . '" target="_blank" rel="noopener">' . esc_html((string) $item['title']) . '</a><span class="oa-item-meta">' . esc_html((string) $item['host']) . '</span></td>';
				echo '<td><span class="oa-badge pr">' . esc_html((string) $item['pr_domain']) . '</span></td>';
				echo '<td><span class="oa-badge type">' . esc_html((string) ($item['opp_label'] ?? 'Opportunity')) . '</span> <span class="oa-badge ' . esc_attr((string) $item['index']) . '">' . esc_html(ucfirst((string) $item['index'])) . '</span></td>';
				echo '<td style="text-align:right;white-space:nowrap"><a class="oa-btn secondary small" href="' . esc_url((string) $item['url']) . '" target="_blank" rel="noopener">Visit &#8599;</a> <a class="oa-btn ghost small" href="' . esc_url($this->appUrl(self::URL_CAMPAIGN_EDIT, $cid)) . '" target="_blank" rel="noopener">Campaign &#8599;</a></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div><div class="oa-card-foot"><span>Auto-synced from your Featured Saved Opportunity in Settings</span><a href="' . esc_url($this->appUrl(self::URL_CAMPAIGN_EDIT, $cid)) . '" target="_blank" rel="noopener">Open full campaign in OppAlerts &#8599;</a></div></section>';

		// Tab 4: Competitor Link Gaps
		echo '<section class="oa-card" data-tab-panel="t-gaps" hidden><div class="oa-card-body flush">';
		if (empty($gaps)) {
			$note = is_array($gap_data) ? (string) ($gap_data['note'] ?? '') : '';
			echo '<p class="oa-muted" style="padding:16px">' . esc_html($note !== '' ? $note : 'No competitor link gaps cached yet.') . '</p>';
		} else {
			echo '<table class="oa-table"><thead><tr><th>Linking Domain</th><th>PageRank</th><th>Backlinks / Outbound</th><th>Competitors Linked</th><th style="text-align:right">Action</th></tr></thead><tbody>';
			foreach ($gaps as $g) {
				echo '<tr><td><span class="oa-item-title">' . esc_html((string) $g['site']) . '</span></td>';
				echo '<td><span class="oa-badge pr">' . esc_html((string) $g['pr']) . '</span></td>';
				echo '<td class="oa-num oa-muted">' . esc_html(number_format_i18n((int) $g['backlinks'])) . ' / ' . esc_html(number_format_i18n((int) $g['outbound'])) . '</td>';
				echo '<td>';
				foreach ((array) ($g['links_to'] ?? []) as $comp) {
					echo '<span class="oa-badge type" style="margin-right:4px">' . esc_html((string) $comp) . '</span>';
				}
				echo '</td><td style="text-align:right"><a class="oa-btn secondary small" href="' . esc_url($this->appUrl(self::URL_LINK_GAP, $cid)) . '" target="_blank" rel="noopener">Open Link Gap &#8599;</a></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div><div class="oa-card-foot"><span>Domains from the OppAlerts Link Graph (0 index searches used)</span><a href="' . esc_url($this->appUrl(self::URL_LINK_GAP, $cid)) . '" target="_blank" rel="noopener">Run full Link Gap analysis &#8599;</a></div></section>';

		echo '</div>';
	}

	//----------------------------------------------------------------------------
	public function RenderSettings(): void
	{
		$settings  = $this->store->GetSettings();
		$connected = $this->client->IsConnected();
		$meta      = $this->store->Get(OppAlerts_Store::KEY_SYNC_META);
		$campaigns = is_array($meta) ? (array) ($meta['campaigns'] ?? []) : [];
		$opps      = is_array($meta) ? (array) ($meta['saved_opps'] ?? []) : [];
		$footprint = $this->store->GetFootprint();

		echo '<div class="wrap oa-wrap">';
		$this->renderFlashNotice();
		echo '<div class="oa-page-head"><div class="oa-page-title"><span class="oa-logo-badge">OA</span><div><h1>OppAlerts Settings</h1><span class="oa-muted">Account connection, PageRank domains, sync schedule, and dashboard widgets</span></div></div><div class="oa-head-controls">';
		$this->renderSyncButton(self::SLUG_SETTINGS);
		echo '</div></div>';

		// 1. Account Connection Card
		echo '<section class="oa-card"><div class="oa-card-head"><h2>OppAlerts Account &amp; Campaign Sync</h2>';
		echo $connected ? '<span class="oa-badge live">Connected</span>' : '<span class="oa-badge unlinked">Not connected</span>';
		echo '</div><div class="oa-card-body">';

		if ($connected)
		{
			echo '<div class="oa-form-row"><div class="oa-form-label">Connection</div><div>';
			echo '<span class="oa-badge type">OAuth 2.0 (PKCE)</span> ';
			echo '<span class="oa-badge type">Read-only (api:read)</span>';
			echo '<p class="oa-form-help">Tokens are encrypted at rest in <code>' . esc_html($this->store->TableName()) . '</code> using your WordPress auth salt.</p>';
			echo '<div style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap">';
			echo '<a class="oa-btn secondary small" href="' . esc_url(self::URL_API_TOKENS) . '" target="_blank" rel="noopener">Connected apps &#8599;</a>';
			echo '<form method="post" data-confirm="Disconnect your OppAlerts account and clear cached campaign data?" data-confirm-yes="Disconnect">';
			wp_nonce_field('oppalerts_action_disconnect');
			echo '<input type="hidden" name="oppalerts_action" value="disconnect">';
			echo '<button type="submit" class="oa-btn danger small">Disconnect</button></form></div></div></div>';

			if (empty($campaigns)) {
				echo '<div class="oa-form-row"><div class="oa-form-label">Active Campaign</div><div>';
				echo '<p style="margin:0 0 8px"><strong>No campaigns found in your OppAlerts account.</strong></p>';
				echo '<a class="oa-btn small" href="' . esc_url(self::URL_CAMPAIGN_NEW) . '" target="_blank" rel="noopener">Create a campaign in OppAlerts &#8599;</a>';
				echo '</div></div>';
			}
		} else {
			echo '<p style="margin-top:0">Without an account, this plugin uses the <strong>Free PageRank API</strong> for PageRank history. Sign in with a free OppAlerts account to unlock new backlinks, unlinked mentions, link prospects, and competitor link gaps.</p>';
			echo '<div style="display:flex;gap:8px;flex-wrap:wrap">';
			echo '<a class="oa-btn" href="' . esc_url(self::URL_FREE_ACCOUNT) . '" target="_blank" rel="noopener">Create free account &#8599;</a>';
			$this->renderSignInButton();
			echo '</div>';
		}
		echo '</div></section>';

		// 2. Main Settings Form
		echo '<form method="post">';
		wp_nonce_field('oppalerts_action_save_settings');
		echo '<input type="hidden" name="oppalerts_action" value="save_settings">';

		if ($connected && !empty($campaigns)) {
			echo '<section class="oa-card"><div class="oa-card-head"><h2>Campaign Selection</h2></div><div class="oa-card-body">';
			echo '<div class="oa-form-row"><div class="oa-form-label">Active Campaign</div><div><select name="campaign_id">';
			foreach ($campaigns as $c) {
				$id = (int) ($c['id'] ?? 0);
				echo '<option value="' . esc_attr((string) $id) . '"' . selected((int) $settings['campaign_id'], $id, false) . '>' . esc_html((string) ($c['label'] ?? ('Campaign #' . $id))) . '</option>';
			}
			echo '</select><p class="oa-form-help">Syncs this campaign\'s business domains, competitors, backlinks, mentions, prospects, and link gaps.</p></div></div>';

			if (!empty($opps)) {
				echo '<div class="oa-form-row"><div class="oa-form-label">Featured Saved Opportunity</div><div><select name="featured_opp_id">';
				foreach ($opps as $o) {
					$oid = (int) ($o['id'] ?? 0);
					echo '<option value="' . esc_attr((string) $oid) . '"' . selected((int) $settings['featured_opp_id'], $oid, false) . '>' . esc_html((string) ($o['label'] ?? ('Opportunity #' . $oid))) . '</option>';
				}
				echo '</select><p class="oa-form-help">Auto-synced into the Link Prospects tab during sync to stay within your daily index search quota.</p></div></div>';
			}
			echo '</div></section>';
		}

		// PageRank History Tracking
		$domains_text = implode("\n", (array) ($settings['custom_pr_domains'] ?? []));
		echo '<section class="oa-card"><div class="oa-card-head"><h2>PageRank History Tracking</h2></div><div class="oa-card-body">';
		if ($connected && !empty($campaigns)) {
			$src = (string) ($settings['pr_domain_source'] ?? 'campaign');
			$cid = (int) ($settings['campaign_id'] ?? 0);
			echo '<div class="oa-form-row"><div class="oa-form-label">Domains on PageRank Chart</div><div><div class="oa-check-list">';
			echo '<label><input type="radio" name="pr_domain_source" value="campaign"' . checked($src, 'campaign', false) . '><span><strong>Use domains from active campaign</strong> (recommended)</span></label>';
			echo '<label><input type="radio" name="pr_domain_source" value="custom"' . checked($src, 'custom', false) . '><span><strong>Track a custom list of domains separately</strong></span></label>';
			echo '</div>';
			echo '<div id="oa-campaign-pr-box" class="oa-notice" style="margin-top:10px"><span>Pulls your business domains and competitors automatically from your active OppAlerts campaign.</span><a href="' . esc_url($this->appUrl(self::URL_CAMPAIGN_EDIT, $cid)) . '" target="_blank" rel="noopener">Edit in OppAlerts &#8599;</a></div>';
			echo '<div id="oa-custom-pr-box" style="margin-top:10px"><textarea name="custom_pr_domains" rows="4" class="large-text code" style="max-width:440px">' . esc_textarea($domains_text) . '</textarea><p class="oa-form-help">One domain per line (any mix of your own sites and competitors).</p></div>';
			echo '</div></div>';
		} else {
			echo '<input type="hidden" name="pr_domain_source" value="custom">';
			echo '<div class="oa-form-row"><div class="oa-form-label">Domains to Track (PageRank Only)</div><div>';
			echo '<textarea name="custom_pr_domains" rows="4" class="large-text code" style="max-width:440px">' . esc_textarea($domains_text) . '</textarea>';
			echo '<p class="oa-form-help">One domain per line (up to 5 in Free PageRank mode). All domains plot together on the PageRank history chart.</p>';
			echo '</div></div>';
		}
		echo '</div></section>';

		// Sync & Widgets
		$cron_time = sprintf('%02d:%02d', (int) $settings['cron_hour'], (int) $settings['cron_minute']);
		echo '<section class="oa-card"><div class="oa-card-head"><h2>Background Sync, Cache &amp; Dashboard Widgets</h2></div><div class="oa-card-body">';
		echo '<div class="oa-form-row"><div class="oa-form-label">Sync Schedule</div><div><select name="sync_schedule">';
		echo '<option value="weekly"' . selected((string) $settings['sync_schedule'], 'weekly', false) . '>Weekly (overnight around ' . esc_html($cron_time) . ')</option>';
		echo '<option value="daily"' . selected((string) $settings['sync_schedule'], 'daily', false) . '>Daily (overnight around ' . esc_html($cron_time) . ')</option>';
		echo '<option value="manual"' . selected((string) $settings['sync_schedule'], 'manual', false) . '>Manual only (click Sync now)</option>';
		echo '</select><p class="oa-form-help">Randomized overnight WP-Cron window assigned on activation. Current table footprint: <code>' . esc_html($this->store->TableName()) . '</code> &middot; <strong>' . esc_html((string) $footprint['rows']) . ' rows (' . esc_html(size_format($footprint['bytes'])) . ')</strong>.</p></div></div>';

		echo '<div class="oa-form-row"><div class="oa-form-label">WordPress Dashboard Widgets</div><div class="oa-check-list">';
		echo '<label><input type="checkbox" name="widget_pagerank" value="1"' . checked(!empty($settings['widget_pagerank']), true, false) . '><span><strong>PageRank History</strong> &mdash; Current PageRank and history chart for tracked domains.</span></label>';
		echo '<label><input type="checkbox" name="widget_opportunities" value="1"' . checked(!empty($settings['widget_opportunities']), true, false) . '><span><strong>Link Prospects &amp; Mentions</strong> &mdash; Tabbed summary of New Backlinks, Unlinked Mentions, Link Prospects, and Link Gaps.</span></label>';
		echo '</div></div>';
		echo '</div><div class="oa-card-foot"><span>All data lives in one table and is removed on uninstall.</span><button type="submit" class="oa-btn">Save Changes</button></div></section>';
		echo '</form>';

		// Separate Clear Cache form (so it doesn't nest inside settings form)
		echo '<form method="post" style="margin-top:8px" data-confirm="Clear all cached PageRank, backlinks, mentions, and prospect data?" data-confirm-yes="Clear cache">';
		wp_nonce_field('oppalerts_action_clear_cache');
		echo '<input type="hidden" name="oppalerts_action" value="clear_cache">';
		echo '<button type="submit" class="oa-btn secondary small">Clear cached data</button></form>';

		// Shared confirm dialog (no window.confirm)
		echo '<dialog id="oa-confirm-dialog" class="oa-dialog"><h3>Please confirm</h3><p data-dialog-msg></p><div class="oa-dialog-actions"><button type="button" class="oa-btn secondary small" data-dialog-no>Cancel</button><button type="button" class="oa-btn danger small" data-dialog-yes>Confirm</button></div></dialog>';
		echo '</div>';
	}

	//----------------------------------------------------------------------------
	public function RenderWidgetPageRank(): void
	{
		$pr     = $this->store->Get(OppAlerts_Store::KEY_PAGERANK);
		$series = is_array($pr) ? (array) ($pr['series'] ?? []) : [];
		$latest = $this->latestPrimaryScore($series);

		echo '<div class="oa-widget">';
		echo '<div class="oa-scores">';
		echo '<div class="oa-score-item"><span class="label">Domain PageRank' . ($latest['host_name'] !== '' ? ' (' . esc_html($latest['host_name']) . ')' : '') . '</span><span class="num">' . esc_html($latest['domain']) . '</span></div>';
		echo '<div class="oa-score-item host"><span class="label">Host PageRank</span><span class="num">' . esc_html($latest['host']) . '</span></div>';
		echo '</div>';
		$this->renderLegend($series);
		echo '<div class="oa-chart-box"><div class="oa-pr-chart" data-compact="true" data-readout="oa-dash-pr-readout" data-series="' . esc_attr((string) wp_json_encode($series)) . '"></div></div>';
		echo '<p class="oa-chart-readout" id="oa-dash-pr-readout"></p>';
		echo '<div class="oa-widget-foot"><span style="display:inline-flex;align-items:center;gap:8px">';
		$this->renderSyncButton('dashboard', true, 'Refresh');
		echo '<a href="' . esc_url(admin_url('admin.php?page=' . self::SLUG_OVERVIEW)) . '">Full overview &rarr;</a></span>';
		echo '<a href="' . esc_url(admin_url('admin.php?page=' . self::SLUG_SETTINGS)) . '">Edit tracked domains</a></div>';
		echo '</div>';
	}

	//----------------------------------------------------------------------------
	public function RenderWidgetOpportunities(): void
	{
		$settings  = $this->store->GetSettings();
		$connected = $this->client->IsConnected();
		$cid       = (int) ($settings['campaign_id'] ?? 0);
		$prosp_url = admin_url('admin.php?page=' . self::SLUG_PROSPECTS);

		echo '<div class="oa-widget oa-tab-scope">';
		if (!$connected) {
			echo '<p style="margin-top:0">Connect a free OppAlerts account to see new backlinks, unlinked mentions, link prospects, and competitor link gaps here.</p>';
			echo '<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><a class="oa-btn small" href="' . esc_url(self::URL_FREE_ACCOUNT) . '" target="_blank" rel="noopener">Create free account &#8599;</a>';
			$this->renderSignInButton(true);
			echo '</div></div>';
			return;
		}
		if ($cid === 0) {
			echo '<p style="margin-top:0">You are signed in, but no campaign is set up yet.</p>';
			echo '<p><a class="oa-btn small" href="' . esc_url(self::URL_CAMPAIGN_NEW) . '" target="_blank" rel="noopener">Create a campaign &#8599;</a></p></div>';
			return;
		}

		$backlinks = $this->getItems(OppAlerts_Store::KEY_BACKLINKS);
		$unlinked  = $this->getItems(OppAlerts_Store::KEY_UNLINKED);
		$prospects = $this->getItems(OppAlerts_Store::KEY_PROSPECTS);
		$gap_data  = $this->store->Get(OppAlerts_Store::KEY_LINK_GAP);
		$gaps      = is_array($gap_data) ? (array) ($gap_data['sites'] ?? []) : [];

		echo '<div class="oa-mini-tabs" data-tab-group>';
		echo '<button type="button" class="oa-mini-tab active" data-tab-target="w-bl"><strong>' . esc_html((string) count($backlinks)) . '</strong>Backlinks</button>';
		echo '<button type="button" class="oa-mini-tab" data-tab-target="w-um"><strong>' . esc_html((string) count($unlinked)) . '</strong>Unlinked</button>';
		echo '<button type="button" class="oa-mini-tab" data-tab-target="w-pr"><strong>' . esc_html((string) count($prospects)) . '</strong>Prospects</button>';
		echo '<button type="button" class="oa-mini-tab" data-tab-target="w-lg"><strong>' . esc_html((string) count($gaps)) . '</strong>Link Gaps</button>';
		echo '</div>';

		$this->renderWidgetItemList('w-bl', $backlinks, false);
		$this->renderWidgetItemList('w-um', $unlinked, true);
		$this->renderWidgetItemList('w-pr', $prospects, true);

		echo '<div data-tab-panel="w-lg" hidden>';
		if (empty($gaps)) {
			echo '<p class="oa-muted">No competitor link gaps cached yet.</p>';
		} else {
			echo '<ul class="oa-widget-list">';
			foreach (array_slice($gaps, 0, 4) as $g) {
				echo '<li><div><span class="oa-item-title">' . esc_html((string) $g['site']) . '</span><span class="oa-item-meta">Links to ' . esc_html((string) count((array) ($g['links_to'] ?? []))) . ' competitors</span></div><span class="oa-badge pr">PR ' . esc_html((string) $g['pr']) . '</span></li>';
			}
			echo '</ul>';
		}
		echo '</div>';

		echo '<div class="oa-widget-foot"><a href="' . esc_url($prosp_url) . '">View all &rarr;</a><a href="' . esc_url($this->appUrl(self::URL_CAMPAIGN_EDIT, $cid)) . '" target="_blank" rel="noopener">Open in OppAlerts &#8599;</a></div>';
		echo '</div>';
	}

	//----------------------------------------------------------------------------
	private function renderWidgetItemList(string $panel_id, array $items, bool $hidden): void
	{
		echo '<div data-tab-panel="' . esc_attr($panel_id) . '"' . ($hidden ? ' hidden' : '') . '>';
		if (empty($items)) {
			echo '<p class="oa-muted">No items cached from the last 7 days.</p>';
		} else {
			echo '<ul class="oa-widget-list">';
			foreach (array_slice($items, 0, 4) as $it) {
				echo '<li><div><a class="oa-item-title" href="' . esc_url((string) $it['url']) . '" target="_blank" rel="noopener">' . esc_html((string) $it['title']) . '</a><span class="oa-item-meta">' . esc_html((string) $it['host']) . '</span></div><span class="oa-badge pr">PR ' . esc_html((string) $it['pr_domain']) . '</span></li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	//----------------------------------------------------------------------------
	private function appUrl(string $base, int $campaign_id): string
	{
		if ($campaign_id > 0) {
			return add_query_arg('campaign', $campaign_id, $base);
		}
		return $base;
	}

	//----------------------------------------------------------------------------
	private function renderSignInButton(bool $small = false): void
	{
		$cls = $small ? 'oa-btn secondary small' : 'oa-btn secondary';
		echo '<form method="post" action="' . esc_url(admin_url('admin.php?page=' . self::SLUG_SETTINGS)) . '" target="_blank" style="display:inline">';
		wp_nonce_field('oppalerts_action_start_oauth');
		echo '<input type="hidden" name="oppalerts_action" value="start_oauth">';
		echo '<button type="submit" class="' . esc_attr($cls) . '">Sign in to OppAlerts &#8599;</button></form>';
	}

	//----------------------------------------------------------------------------
	private function renderSyncButton(string $return_page, bool $small = false, string $label = 'Sync now'): void
	{
		$cls = $small ? 'oa-btn secondary small' : 'oa-btn secondary';
		echo '<form method="post" action="' . esc_url(admin_url('admin.php?page=' . self::SLUG_SETTINGS)) . '" style="display:inline">';
		wp_nonce_field('oppalerts_action_sync_now');
		echo '<input type="hidden" name="oppalerts_action" value="sync_now">';
		echo '<input type="hidden" name="return_page" value="' . esc_attr($return_page) . '">';
		echo '<button type="submit" class="' . esc_attr($cls) . '">&#8635; ' . esc_html($label) . '</button></form>';
	}

	//----------------------------------------------------------------------------
	private function menuIconUri(): string
	{
		// Pure vector paths (no <mask> or <text>, which WP svg-painter.js overwrites).
		// Draws a bold "OA" monogram + corner alert dot using fill-rule="evenodd".
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">'
			. '<path fill="black" fill-rule="evenodd" d="'
			. 'M4.8 5C2.5 5 1 6.7 1 10.5S2.5 16 4.8 16s3.8-1.7 3.8-5.5S7.1 5 4.8 5z'
			. 'M4.8 7.2c1 0 1.6.9 1.6 3.3s-.6 3.3-1.6 3.3-1.6-.9-1.6-3.3.6-3.3 1.6-3.3z'
			. 'M13.3 5h2.1l3.3 11h-2.3l-.6-2.4h-2.9l-.6 2.4h-2.3L13.3 5z'
			. 'M14.35 7.8l-.95 3.8h1.9l-.95-3.8z'
			. '"/>'
			. '<circle cx="17.8" cy="2.6" r="2.1" fill="black"/>'
			. '</svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return 'data:image/svg+xml;base64,' . base64_encode($svg);
	}

	//----------------------------------------------------------------------------
	private function renderLegend(array $series): void
	{
		if (empty($series)) {
			return;
		}
		$palette = ['#2f6f68', '#3b6ea5', '#8a5417', '#7c4d8b', '#b5485d', '#3e7d47'];
		echo '<div class="oa-legend">';
		$i = 0;
		foreach ($series as $host => $months) {
			$color = $palette[$i % count($palette)];
			$last  = '-';
			if (is_array($months) && !empty($months)) {
				ksort($months);
				$pt   = end($months);
				$last = is_array($pt) && isset($pt['domain']) && $pt['domain'] !== null ? (string) $pt['domain'] : '-';
			}
			echo '<span><i class="oa-swatch" style="background:' . esc_attr($color) . '"></i>' . esc_html((string) $host) . ' (' . esc_html($last) . ')</span>';
			$i++;
		}
		echo '</div>';
	}

	//----------------------------------------------------------------------------
	private function renderFlashNotice(): void
	{
		$flash = $this->store->Get(OppAlerts_Store::KEY_FLASH);
		if (!is_array($flash) || empty($flash['msg'])) {
			return;
		}
		$this->store->Delete(OppAlerts_Store::KEY_FLASH);
		$type = (string) ($flash['type'] ?? 'ok');
		$msg  = (string) $flash['msg'];
		$cls  = $type === 'error' ? 'notice-error' : 'notice-success';
		echo '<div class="notice ' . esc_attr($cls) . ' is-dismissible"><p>' . esc_html($msg) . '</p></div>';
	}

	//----------------------------------------------------------------------------
	private function redirectNotice(string $page, string $type, string $message): void
	{
		$this->store->Set(
			OppAlerts_Store::KEY_FLASH,
			[
				'type' => $type,
				'msg'  => $message,
			]
		);
		$url = $page === 'dashboard'
			? admin_url('index.php')
			: add_query_arg(['page' => $page], admin_url('admin.php'));
		wp_safe_redirect($url);
		exit;
	}

	//----------------------------------------------------------------------------
	private function getItems(string $key): array
	{
		$row = $this->store->Get($key);
		return is_array($row) ? (array) ($row['items'] ?? []) : [];
	}

	//----------------------------------------------------------------------------
	private function latestPrimaryScore(array $series): array
	{
		if (empty($series)) {
			return ['host_name' => '', 'domain' => '-', 'host' => '-'];
		}
		$first_host = (string) array_key_first($series);
		$months     = (array) ($series[$first_host] ?? []);
		if (empty($months)) {
			return ['host_name' => $first_host, 'domain' => '-', 'host' => '-'];
		}
		ksort($months);
		$pt = end($months);
		return [
			'host_name' => $first_host,
			'domain'    => is_array($pt) && isset($pt['domain']) && $pt['domain'] !== null ? (string) $pt['domain'] : '-',
			'host'      => is_array($pt) && isset($pt['host']) && $pt['host'] !== null ? (string) $pt['host'] : '-',
		];
	}

	//----------------------------------------------------------------------------
	/** @param array|false $meta */
	private function formatLastSync($meta): string
	{
		if (!is_array($meta) || empty($meta['last_sync_at'])) {
			return 'Never';
		}
		$ts = (int) $meta['last_sync_at'];
		return human_time_diff($ts, time()) . ' ago';
	}
}
