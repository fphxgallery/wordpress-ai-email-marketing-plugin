<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AIEM_Admin {

	public function __construct() {
		add_action( 'admin_menu',            [ $this, 'register_menus' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'admin_post_aiem_save_list',       [ $this, 'handle_save_list' ] );
		add_action( 'admin_post_aiem_delete_list',     [ $this, 'handle_delete_list' ] );
		add_action( 'admin_post_aiem_add_subscriber',  [ $this, 'handle_add_subscriber' ] );
		add_action( 'admin_post_aiem_save_settings',   [ $this, 'handle_save_settings' ] );
		add_action( 'admin_post_aiem_delete_campaign',    [ $this, 'handle_delete_campaign' ] );
		add_action( 'admin_post_aiem_duplicate_campaign', [ $this, 'handle_duplicate_campaign' ] );
		add_action( 'admin_post_aiem_purge_logs',          [ $this, 'handle_purge_logs' ] );
		add_action( 'admin_post_aiem_bulk_subscribers',    [ $this, 'handle_bulk_subscribers' ] );
		add_action( 'admin_post_aiem_export_subscribers', [ $this, 'handle_export_subscribers' ] );
	}

	public function register_menus(): void {
		add_menu_page(
			'Email Marketing',
			'Email Marketing',
			'manage_options',
			'aiem-dashboard',
			[ $this, 'page_dashboard' ],
			'dashicons-email-alt',
			30
		);

		add_submenu_page( 'aiem-dashboard', 'Dashboard',   'Dashboard',   'manage_options', 'aiem-dashboard',    [ $this, 'page_dashboard' ] );
		add_submenu_page( 'aiem-dashboard', 'Campaigns',   'Campaigns',   'manage_options', 'aiem-campaigns',    [ $this, 'page_campaigns' ] );
		add_submenu_page( 'aiem-dashboard', 'Audience',    'Audience',    'manage_options', 'aiem-audience',     [ $this, 'page_audience' ] );
		add_submenu_page( 'aiem-dashboard', 'Forms',       'Forms',       'manage_options', 'aiem-forms',        [ $this, 'page_forms' ] );
		add_submenu_page( 'aiem-dashboard', 'Workflows',   'Workflows',   'manage_options', 'aiem-workflows',    [ $this, 'page_workflows' ] );
		add_submenu_page( 'aiem-dashboard', 'Reports',     'Reports',     'manage_options', 'aiem-reports',      [ $this, 'page_reports' ] );
		add_submenu_page( 'aiem-dashboard', 'Logs',         'Logs',         'manage_options', 'aiem-logs',          [ $this, 'page_logs' ] );
		add_submenu_page( 'aiem-dashboard', 'Email Editor', 'Email Editor', 'manage_options', 'aiem-email-editor',  [ $this, 'page_email_editor' ] );
		add_submenu_page( 'aiem-dashboard', 'Settings',    'Settings',     'manage_options', 'aiem-settings',      [ $this, 'page_settings' ] );
		add_submenu_page( 'aiem-dashboard', 'Info',        'Info',         'manage_options', 'aiem-info',           [ $this, 'page_info' ] );

		add_submenu_page( null, 'Edit Campaign',       'Edit Campaign',       'manage_options', 'aiem-campaign-edit',       [ $this, 'page_campaign_edit' ] );
		add_submenu_page( null, 'Edit Form',           'Edit Form',           'manage_options', 'aiem-form-edit',           [ $this, 'page_form_edit' ] );
		add_submenu_page( null, 'Edit Email Template', 'Edit Email Template', 'manage_options', 'aiem-email-template-edit', [ $this, 'page_email_template_edit' ] );
	}

	public function enqueue_assets( string $hook ): void {
		if ( strpos( $hook, 'aiem-' ) === false ) {
			return;
		}

		wp_enqueue_style( 'aiem-admin', AIEM_PLUGIN_URL . 'assets/css/aiem-admin.css', [], AIEM_VERSION );
		wp_enqueue_script( 'aiem-admin', AIEM_PLUGIN_URL . 'assets/js/aiem-admin.js', [ 'jquery' ], AIEM_VERSION, true );
		wp_localize_script( 'aiem-admin', 'aiemAdmin', [
			'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
			'nonce'              => wp_create_nonce( 'aiem_admin_nonce' ),
			'adminEmail'         => get_option( 'admin_email' ),
			'defaultPrompt'         => AIEM_OpenAI::default_body_prompt(),
			'defaultTemplatePrompt' => AIEM_OpenAI::default_template_prompt(),
		] );

		if ( strpos( $hook, 'aiem-dashboard' ) !== false ) {
			wp_enqueue_script( 'aiem-dashboard', AIEM_PLUGIN_URL . 'assets/js/aiem-dashboard.js', [], AIEM_VERSION, true );
		}

		// Email template gallery + three-pane editor.
		if ( strpos( $hook, 'aiem-email-editor' ) !== false || strpos( $hook, 'aiem-email-template-edit' ) !== false ) {
			wp_enqueue_style( 'aiem-email-editor', AIEM_PLUGIN_URL . 'assets/css/aiem-email-editor.css', [ 'aiem-admin' ], AIEM_VERSION );
		}
		if ( strpos( $hook, 'aiem-email-template-edit' ) !== false ) {
			wp_enqueue_media();
			wp_enqueue_script( 'aiem-email-editor', AIEM_PLUGIN_URL . 'assets/js/aiem-email-editor.js', [ 'jquery', 'aiem-admin' ], AIEM_VERSION, true );
		}
	}

	// ── Pages ──────────────────────────────────────────────────────────────

	public function page_dashboard(): void {
		$ranges = [ 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days' ];
		$days   = (int) ( $_GET['range'] ?? 7 );
		if ( ! isset( $ranges[ $days ] ) ) {
			$days = 7;
		}
		$period = strtolower( $ranges[ $days ] );

		$data   = AIEM_DB::get_dashboard_data( $days );
		$lists  = AIEM_DB::get_lists();
		$top    = AIEM_DB::get_top_campaigns( 5 );
		$recent = AIEM_DB::get_activity_feed( 8 );
		$cur    = $data['current'];
		$old    = $data['previous'];

		$rate = static fn( int $part, int $whole ): float => $whole > 0 ? round( $part / $whole * 100, 1 ) : 0.0;

		// Series identity: one fixed color per measure, shared by the KPI cards,
		// the legend and the chart. Palette validated for color-blind separation.
		$colors = [ 'send' => '#2a78d6', 'open' => '#eb6834', 'click' => '#1baf7a', 'new' => '#eda100', 'unsubscribe' => '#e87ba4' ];
		$labels = [ 'send' => 'Sent', 'open' => 'Opens', 'click' => 'Clicks', 'new' => 'New subscribers', 'unsubscribe' => 'Unsubscribes' ];

		// Change vs the previous period. Counts: percent change. Rates: points.
		$change = static function ( float $now, float $before, bool $is_rate ) {
			if ( $is_rate ) {
				return [ round( $now - $before, 1 ), 'pts' ];
			}
			if ( $before <= 0 ) {
				return $now > 0 ? [ null, 'new' ] : [ 0.0, '%' ];
			}
			return [ round( ( $now - $before ) / $before * 100, 1 ), '%' ];
		};

		$open_rate  = $rate( $cur['open_u'], $cur['send'] );
		$click_rate = $rate( $cur['click_u'], $cur['send'] );
		$kpis = [
			[ 'key' => 'send',        'label' => 'Emails sent',     'value' => number_format( $cur['send'] ),        'change' => $change( $cur['send'], $old['send'], false ),               'up_is_good' => true,  'tip' => 'Emails delivered to your mail server in this period.' ],
			[ 'key' => 'open',        'label' => 'Open rate',       'value' => $open_rate . '%',                     'change' => $change( $open_rate, $rate( $old['open_u'], $old['send'] ), true ),  'up_is_good' => true,  'tip' => 'Emails opened at least once, as a share of emails sent.' ],
			[ 'key' => 'click',       'label' => 'Click rate',      'value' => $click_rate . '%',                    'change' => $change( $click_rate, $rate( $old['click_u'], $old['send'] ), true ), 'up_is_good' => true,  'tip' => 'Emails with at least one link click, as a share of emails sent.' ],
			[ 'key' => 'new',         'label' => 'New subscribers', 'value' => number_format( $cur['new'] ),         'change' => $change( $cur['new'], $old['new'], false ),                 'up_is_good' => true,  'tip' => 'People who subscribed or confirmed in this period.' ],
			[ 'key' => 'unsubscribe', 'label' => 'Unsubscribes',    'value' => number_format( $cur['unsubscribe'] ), 'change' => $change( $cur['unsubscribe'], $old['unsubscribe'], false ), 'up_is_good' => false, 'tip' => 'People who unsubscribed in this period.' ],
		];

		$chart = [
			'dates'  => $data['dates'],
			'series' => [],
		];
		foreach ( $labels as $key => $label ) {
			$chart['series'][] = [ 'key' => $key, 'label' => $label, 'color' => $colors[ $key ], 'values' => $data['series'][ $key ] ];
		}
		$has_activity = array_sum( array_map( 'array_sum', $data['series'] ) ) > 0;

		// Audience breakdowns.
		$active        = (int) ( $data['by_status']['subscribed'] ?? 0 );
		$source_names  = [ 'form' => 'Signup form', 'import' => 'CSV import', 'manual' => 'Added manually', 'resubscribe' => 'Re-subscribed' ];
		$sources       = [];
		foreach ( $data['by_source'] as $src => $n ) {
			$sources[ $source_names[ $src ] ?? ucfirst( $src ) ] = $n;
		}
		$list_counts = [];
		foreach ( $lists as $l ) {
			$list_counts[ $l->name ] = (int) $l->subscriber_count;
		}
		arsort( $list_counts );
		$top_list = $list_counts ? array_key_first( $list_counts ) : '—';

		// Status colors are reserved for state; each also carries a text label.
		$status_meta = [
			'subscribed'   => [ 'Subscribed',   '#0ca30c' ],
			'unconfirmed'  => [ 'Unconfirmed',  '#fab219' ],
			'unsubscribed' => [ 'Unsubscribed', '#ec835a' ],
			'bounced'      => [ 'Bounced',      '#d03b3b' ],
			'inactive'     => [ 'Inactive',     '#9ca3af' ],
		];
		$status_total = array_sum( $data['by_status'] );
		$before_new   = max( 0, $active - $cur['new'] );
		$growth       = $before_new > 0 ? round( $cur['new'] / $before_new * 100, 1 ) : null;

		$bars = function ( array $rows, string $empty ): void {
			if ( ! $rows || max( $rows ) <= 0 ) {
				echo '<p class="aiem-dash-empty">' . esc_html( $empty ) . '</p>';
				return;
			}
			$max = max( $rows );
			echo '<div class="aiem-hbars">';
			foreach ( array_slice( $rows, 0, 6, true ) as $name => $n ) {
				$pct = $max > 0 ? max( 1, round( $n / $max * 100 ) ) : 0;
				printf(
					'<div class="aiem-hbar" tabindex="0" data-tip="%1$s" data-tip-value="%2$s"><span class="aiem-hbar-name" title="%1$s">%3$s</span><span class="aiem-hbar-track"><span class="aiem-hbar-fill" style="width:%4$d%%"></span></span><span class="aiem-hbar-val">%2$s</span></div>',
					esc_attr( $name ),
					esc_attr( number_format( $n ) ),
					esc_html( $name ),
					(int) $pct
				);
			}
			echo '</div>';
		};
		?>
		<div class="wrap aiem-wrap aiem-dash">
			<h1>
				Dashboard
				<span class="aiem-range" role="group" aria-label="Date range">
					<?php foreach ( $ranges as $n => $range_label ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-dashboard&range=' . $n ) ); ?>"
						   class="<?php echo $n === $days ? 'is-on' : ''; ?>"<?php echo $n === $days ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $range_label ); ?></a>
					<?php endforeach; ?>
				</span>
			</h1>

			<div class="aiem-kpis">
				<?php foreach ( $kpis as $kpi ) :
					[ $delta, $unit ] = $kpi['change'];
					$dir   = $delta === null ? 'up' : ( $delta > 0 ? 'up' : ( $delta < 0 ? 'down' : 'flat' ) );
					$good  = $dir === 'flat' ? 'flat' : ( ( $dir === 'up' ) === $kpi['up_is_good'] ? 'good' : 'bad' );
					$text  = $delta === null ? 'New' : ( ( $delta > 0 ? '+' : '' ) . $delta . ( $unit === 'pts' ? ' pts' : '%' ) );
					$title = $delta === null ? 'Nothing in the previous period to compare with' : 'Change vs the previous ' . $days . ' days';
					?>
					<div class="aiem-kpi">
						<div class="aiem-kpi-top">
							<span class="aiem-kpi-label"><?php echo esc_html( $kpi['label'] ); ?> <span class="dashicons dashicons-info-outline" title="<?php echo esc_attr( $kpi['tip'] ); ?>"></span></span>
							<span class="aiem-kpi-period"><?php echo esc_html( ucfirst( $period ) ); ?></span>
						</div>
						<span class="aiem-kpi-key" style="background:<?php echo esc_attr( $colors[ $kpi['key'] ] ); ?>"></span>
						<div class="aiem-kpi-bottom">
							<span class="aiem-kpi-value"><?php echo esc_html( $kpi['value'] ); ?></span>
							<span class="aiem-trend is-<?php echo esc_attr( $good ); ?>" title="<?php echo esc_attr( $title ); ?>">
								<span class="dashicons dashicons-arrow-<?php echo $dir === 'down' ? 'down' : ( $dir === 'flat' ? 'right' : 'up' ); ?>-alt" aria-hidden="true"></span><?php echo esc_html( $text ); ?>
							</span>
						</div>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="aiem-panel aiem-chart-card">
				<div class="aiem-chart-head">
					<h3>Overall statistics</h3>
					<div class="aiem-legend" id="aiem-chart-legend" aria-label="Show or hide series"></div>
				</div>
				<div class="aiem-chart" id="aiem-chart" role="img" aria-label="<?php echo esc_attr( 'Daily sent, opens, clicks, new subscribers and unsubscribes, ' . $period ); ?>"></div>
				<?php if ( ! $has_activity ) : ?>
					<p class="aiem-dash-empty">No activity in the <?php echo esc_html( $period ); ?> yet. Send a campaign to see it here.</p>
				<?php endif; ?>
				<details class="aiem-chart-table">
					<summary>View as table</summary>
					<table class="aiem-panel-table">
						<thead><tr><th>Day</th><?php foreach ( $labels as $label ) : ?><th><?php echo esc_html( $label ); ?></th><?php endforeach; ?></tr></thead>
						<tbody>
						<?php foreach ( array_reverse( array_keys( $data['dates'] ) ) as $i ) : ?>
							<tr>
								<td><?php echo esc_html( date_i18n( 'M j', strtotime( $data['dates'][ $i ] ) ) ); ?></td>
								<?php foreach ( array_keys( $labels ) as $key ) : ?><td><?php echo number_format( $data['series'][ $key ][ $i ] ); ?></td><?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</details>
				<script type="application/json" id="aiem-chart-data"><?php echo wp_json_encode( $chart, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
			</div>

			<div class="aiem-dash-row">
				<div class="aiem-panel">
					<div class="aiem-card-head"><h3>Subscribers by source</h3><span>Active now</span></div>
					<?php $bars( $sources, 'No active subscribers yet.' ); ?>
				</div>

				<div class="aiem-panel">
					<div class="aiem-card-head"><h3>Subscribers by list</h3><span>Active now</span></div>
					<?php $bars( $list_counts, 'No lists yet.' ); ?>
				</div>

				<div class="aiem-panel">
					<div class="aiem-card-head"><h3>Audience</h3><span><?php echo esc_html( ucfirst( $period ) ); ?></span></div>
					<div class="aiem-donut-wrap">
						<div class="aiem-donut">
							<svg viewBox="0 0 42 42" role="img" aria-label="Audience by status">
								<circle cx="21" cy="21" r="15.915" fill="none" stroke="#f0f0f1" stroke-width="5"></circle>
								<?php
								$offset = 25; // start at 12 o'clock
								$gap    = 0.9; // surface gap between segments
								foreach ( $status_meta as $status => $meta ) :
									$n = (int) ( $data['by_status'][ $status ] ?? 0 );
									if ( $n <= 0 || $status_total <= 0 ) {
										continue;
									}
									$share = $n / $status_total * 100;
									$len   = max( 0.5, $share - ( $share < 100 ? $gap : 0 ) );
									printf(
										'<circle class="aiem-donut-seg" tabindex="0" cx="21" cy="21" r="15.915" fill="none" stroke="%s" stroke-width="5" stroke-dasharray="%s %s" stroke-dashoffset="%s" data-tip="%s" data-tip-value="%s"></circle>',
										esc_attr( $meta[1] ),
										esc_attr( round( $len, 3 ) ),
										esc_attr( round( 100 - $len, 3 ) ),
										esc_attr( round( $offset, 3 ) ),
										esc_attr( $meta[0] ),
										esc_attr( number_format( $n ) . ' (' . round( $share, 1 ) . '%)' )
									);
									$offset -= $share;
								endforeach;
								?>
							</svg>
							<div class="aiem-donut-center">
								<strong><?php echo esc_html( number_format( $active ) ); ?></strong>
								<span>active</span>
							</div>
						</div>
						<dl class="aiem-donut-stats">
							<div><dt>Growth</dt><dd><?php echo esc_html( $growth === null ? '—' : '+' . $growth . '%' ); ?></dd></div>
							<div><dt>New subscribers</dt><dd><?php echo esc_html( number_format( $cur['new'] ) ); ?></dd></div>
							<div><dt>Largest list</dt><dd class="is-text" title="<?php echo esc_attr( $top_list ); ?>"><?php echo esc_html( $top_list ); ?></dd></div>
						</dl>
					</div>
					<ul class="aiem-donut-legend">
						<?php foreach ( $status_meta as $status => $meta ) : ?>
							<li><span class="aiem-swatch" style="background:<?php echo esc_attr( $meta[1] ); ?>"></span><?php echo esc_html( $meta[0] ); ?> <strong><?php echo esc_html( number_format( (int) ( $data['by_status'][ $status ] ?? 0 ) ) ); ?></strong></li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>

			<div class="aiem-dashboard-grid">
				<div class="aiem-panel">
					<div class="aiem-card-head"><h3>Recent activity</h3><a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-logs' ) ); ?>">View all logs</a></div>
					<?php if ( empty( $recent ) ) : ?>
						<p class="aiem-dash-empty">No activity logged yet.</p>
					<?php else : ?>
					<table class="aiem-panel-table">
						<thead><tr><th>Event</th><th>Who / what</th><th>Details</th><th>When</th></tr></thead>
						<tbody>
						<?php foreach ( $recent as $item ) : ?>
							<tr>
								<td><?php echo $this->event_badge( $item['type'] ); ?></td>
								<td><?php
								if ( 'campaign_sent' === $item['type'] ) {
									echo '<a href="' . esc_url( admin_url( 'admin.php?page=aiem-campaign-edit&campaign_id=' . $item['campaign_id'] ) ) . '">' . esc_html( $item['name'] ?: '(untitled)' ) . '</a>';
								} elseif ( $item['email'] ) {
									echo '<a href="' . esc_url( admin_url( 'admin.php?page=aiem-audience&s=' . rawurlencode( $item['email'] ) ) ) . '">' . esc_html( $item['email'] ) . '</a>';
								} else {
									echo '—';
								}
								?></td>
								<td class="aiem-activity-detail"><?php
								$detail = $item['detail'];
								if ( '' === $detail && $item['name'] ) {
									$detail = $item['name'];
								}
								echo $detail !== '' ? '<span title="' . esc_attr( $detail ) . '">' . esc_html( $detail ) . '</span>' : '<span class="aiem-muted">—</span>';
								?></td>
								<td class="aiem-muted" title="<?php echo esc_attr( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $item['ts'] ) ); ?>"><?php
								echo esc_html( ( time() - $item['ts'] ) < DAY_IN_SECONDS
									? sprintf( '%s ago', human_time_diff( $item['ts'] ) )
									: wp_date( 'M j, g:i a', $item['ts'] ) );
								?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<?php endif; ?>
				</div>

				<div class="aiem-panel">
					<div class="aiem-card-head"><h3>Top campaigns by open rate</h3><span>All time</span></div>
					<?php if ( empty( $top ) ) : ?>
						<p class="aiem-dash-empty">No campaigns sent yet.</p>
					<?php else : ?>
					<table class="aiem-panel-table">
						<thead><tr><th>Campaign</th><th>Sent</th><th>Open rate</th></tr></thead>
						<tbody>
						<?php foreach ( $top as $c ) : ?>
							<tr>
								<td>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-reports&campaign_id=' . $c->id ) ); ?>"><?php echo esc_html( $c->subject ?: $c->name ); ?></a>
									<div style="font-size:12px;color:#6b7280"><?php echo esc_html( $c->name . ( $c->sent_at ? ' · ' . mysql2date( 'M j, Y', $c->sent_at ) : '' ) ); ?></div>
								</td>
								<td><?php echo number_format( $c->total_sent ); ?></td>
								<td><?php echo esc_html( $c->open_rate ); ?>%</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	public function page_forms(): void {
		$forms = AIEM_DB::get_forms();
		$lists = AIEM_DB::get_lists();
		?>
		<div class="wrap aiem-wrap">
			<h1>Forms <a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-form-edit' ) ); ?>" class="page-title-action">+ New Form</a></h1>
			<?php $this->show_notice(); ?>

			<?php if ( empty( $forms ) ) : ?>
				<p>No forms yet. <a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-form-edit' ) ); ?>">Create your first form</a>.</p>
			<?php else : ?>
			<table class="wp-list-table widefat fixed striped aiem-table">
				<thead>
					<tr><th>Name</th><th>List</th><th>Fields</th><th>Shortcode</th><th>Created</th><th>Actions</th></tr>
				</thead>
				<tbody>
				<?php foreach ( $forms as $f ) :
					$fields   = json_decode( $f->fields, true ) ?: [];
					$f_labels = [];
					$f_labels[] = 'Email';
					foreach ( $fields as $field ) {
						$type = $field['type'] ?? '';
						if ( $type === 'first_name' ) $f_labels[] = 'First Name';
						if ( $type === 'last_name' )  $f_labels[] = 'Last Name';
						if ( $type === 'gdpr' )       $f_labels[] = 'GDPR';
					}
					$shortcode = '[aiem_subscribe form_id="' . (int) $f->id . '"]';
				?>
					<tr id="aiem-form-row-<?php echo (int) $f->id; ?>">
						<td><strong><?php echo esc_html( $f->name ); ?></strong></td>
						<td><?php echo esc_html( $f->list_name ?? "List #{$f->list_id}" ); ?></td>
						<td><span style="font-size:12px;color:#6b7280"><?php echo esc_html( implode( ', ', $f_labels ) ); ?></span></td>
						<td>
							<code style="font-size:11px"><?php echo esc_html( $shortcode ); ?></code>
							<button type="button" class="button-link aiem-copy-form-sc" data-shortcode="<?php echo esc_attr( $shortcode ); ?>" style="margin-left:6px;font-size:12px">Copy</button>
						</td>
						<td><?php echo esc_html( date( 'M j, Y', strtotime( $f->created_at ) ) ); ?></td>
						<td>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-form-edit&form_id=' . $f->id ) ); ?>">Edit</a>
							&nbsp;|&nbsp;
							<button type="button" class="button-link aiem-danger aiem-form-delete" data-id="<?php echo (int) $f->id; ?>">Delete</button>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>
		</div>
		<?php
	}

	public function page_form_edit(): void {
		$form_id = (int) ( $_GET['form_id'] ?? 0 );
		$form    = $form_id ? AIEM_DB::get_form( $form_id ) : null;
		$lists   = AIEM_DB::get_lists();

		$fields   = $form ? ( json_decode( $form->fields, true ) ?: [] ) : [];
		$settings = $form ? ( json_decode( $form->settings, true ) ?: [] ) : [];

		// Parse field config
		$fn_enabled = false; $fn_ph = 'First name';
		$ln_enabled = false; $ln_ph = 'Last name';
		$gdpr_enabled = false; $gdpr_text = 'I agree to receive email updates.';
		foreach ( $fields as $field ) {
			$type = $field['type'] ?? '';
			if ( $type === 'first_name' ) { $fn_enabled = true;   $fn_ph    = $field['placeholder'] ?? $fn_ph; }
			if ( $type === 'last_name' )  { $ln_enabled = true;   $ln_ph    = $field['placeholder'] ?? $ln_ph; }
			if ( $type === 'gdpr' )       { $gdpr_enabled = true; $gdpr_text = $field['text'] ?? $gdpr_text; }
		}

		$btn_text    = $settings['button_text']      ?? 'Subscribe';
		$success_msg = $settings['success_message']  ?? "Thanks! You've been subscribed.";
		$form_title  = $settings['title']            ?? '';
		$form_desc   = $settings['description']      ?? '';
		$btn_color   = $settings['button_color']     ?? '';
		$btn_txt_col = $settings['button_text_color'] ?? '';

		$shortcode = $form_id ? '[aiem_subscribe form_id="' . $form_id . '"]' : '';
		?>
		<div class="wrap aiem-wrap">
			<h1>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-forms' ) ); ?>" class="aiem-back">&larr; Forms</a>
				<?php echo $form ? 'Edit Form: ' . esc_html( $form->name ) : 'New Form'; ?>
			</h1>
			<?php $this->show_notice(); ?>

			<div style="max-width:720px">
				<input type="hidden" id="aiem-form-id" value="<?php echo $form_id; ?>" />

				<div class="aiem-panel">
					<h3>Form Details</h3>
					<table class="form-table aiem-form-table">
						<tr>
							<th>Form Name <span class="aiem-required">*</span></th>
							<td><input type="text" id="aiem-form-name" class="regular-text" value="<?php echo esc_attr( $form->name ?? '' ); ?>" placeholder="e.g. Newsletter Signup" /></td>
						</tr>
						<tr>
							<th>Subscriber List <span class="aiem-required">*</span></th>
							<td>
								<select id="aiem-form-list-id" style="min-width:220px">
									<option value="">— Select List —</option>
									<?php foreach ( $lists as $l ) : ?>
										<option value="<?php echo (int) $l->id; ?>" <?php selected( (int) ( $form->list_id ?? 0 ), (int) $l->id ); ?>>
											<?php echo esc_html( $l->name ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<?php if ( empty( $lists ) ) : ?>
									<p class="description"><a href="<?php echo esc_url( admin_url('admin.php?page=aiem-audience') ); ?>">Create a list first</a></p>
								<?php endif; ?>
							</td>
						</tr>
					</table>
				</div>

				<div class="aiem-panel">
					<h3>Fields</h3>
					<p class="description" style="margin-bottom:16px">Email is always collected. Toggle additional fields below.</p>
					<table class="form-table aiem-form-table">
						<tr>
							<th>Email</th>
							<td><span class="aiem-badge aiem-status-subscribed">Always shown</span> <span class="description">Required — cannot be removed.</span></td>
						</tr>
						<tr>
							<th>First Name</th>
							<td>
								<label>
									<input type="checkbox" id="aiem-field-first-name" <?php checked( $fn_enabled ); ?> />
									Show field
								</label>
								<span class="aiem-field-placeholder-wrap" style="<?php echo $fn_enabled ? '' : 'display:none'; ?>">
									&nbsp;&nbsp;Placeholder:
									<input type="text" id="aiem-fn-placeholder" value="<?php echo esc_attr( $fn_ph ); ?>" class="regular-text" />
								</span>
							</td>
						</tr>
						<tr>
							<th>Last Name</th>
							<td>
								<label>
									<input type="checkbox" id="aiem-field-last-name" <?php checked( $ln_enabled ); ?> />
									Show field
								</label>
								<span class="aiem-field-placeholder-wrap" style="<?php echo $ln_enabled ? '' : 'display:none'; ?>">
									&nbsp;&nbsp;Placeholder:
									<input type="text" id="aiem-ln-placeholder" value="<?php echo esc_attr( $ln_ph ); ?>" class="regular-text" />
								</span>
							</td>
						</tr>
						<tr>
							<th>GDPR Checkbox</th>
							<td>
								<label>
									<input type="checkbox" id="aiem-field-gdpr" <?php checked( $gdpr_enabled ); ?> />
									Show GDPR consent checkbox (required to submit)
								</label>
								<div id="aiem-gdpr-text-wrap" style="<?php echo $gdpr_enabled ? '' : 'display:none'; ?>margin-top:8px">
									<label class="aiem-wf-field-label">Consent text</label>
									<textarea id="aiem-gdpr-text" rows="2" class="large-text"><?php echo esc_textarea( $gdpr_text ); ?></textarea>
								</div>
							</td>
						</tr>
					</table>
				</div>

				<div class="aiem-panel">
					<h3>Settings</h3>
					<table class="form-table aiem-form-table">
						<tr>
							<th>Button Text</th>
							<td><input type="text" id="aiem-form-btn-text" class="regular-text" value="<?php echo esc_attr( $btn_text ); ?>" /></td>
						</tr>
						<tr>
							<th>Success Message</th>
							<td><input type="text" id="aiem-form-success-msg" class="large-text" value="<?php echo esc_attr( $success_msg ); ?>" /></td>
						</tr>
						<tr>
							<th>Form Title <span style="font-weight:400;color:#6b7280">(optional)</span></th>
							<td><input type="text" id="aiem-form-title" class="regular-text" value="<?php echo esc_attr( $form_title ); ?>" placeholder="e.g. Join our newsletter" /></td>
						</tr>
						<tr>
							<th>Description <span style="font-weight:400;color:#6b7280">(optional)</span></th>
							<td><input type="text" id="aiem-form-desc" class="large-text" value="<?php echo esc_attr( $form_desc ); ?>" placeholder="e.g. Get updates delivered to your inbox." /></td>
						</tr>
						<tr>
							<th>Button Background <span style="font-weight:400;color:#6b7280">(optional)</span></th>
							<td>
								<input type="color" id="aiem-form-btn-color" value="<?php echo esc_attr( $btn_color ?: '#7c3aed' ); ?>" />
								<label style="margin-left:8px;font-size:13px">
									<input type="checkbox" id="aiem-form-btn-color-enabled" <?php checked( ! empty( $btn_color ) ); ?> />
									Override default
								</label>
							</td>
						</tr>
						<tr>
							<th>Button Text Color <span style="font-weight:400;color:#6b7280">(optional)</span></th>
							<td>
								<input type="color" id="aiem-form-btn-txt-color" value="<?php echo esc_attr( $btn_txt_col ?: '#ffffff' ); ?>" />
								<label style="margin-left:8px;font-size:13px">
									<input type="checkbox" id="aiem-form-btn-txt-color-enabled" <?php checked( ! empty( $btn_txt_col ) ); ?> />
									Override default
								</label>
							</td>
						</tr>
					</table>
				</div>

				<?php if ( $shortcode ) : ?>
				<div class="aiem-panel" style="background:#f9fafb">
					<strong>Shortcode:</strong>
					<code id="aiem-form-shortcode-display"><?php echo esc_html( $shortcode ); ?></code>
					<button type="button" class="button button-small" id="aiem-form-copy-sc" data-shortcode="<?php echo esc_attr( $shortcode ); ?>" style="margin-left:8px">Copy</button>
				</div>
				<?php endif; ?>

				<div style="margin-top:8px">
					<button type="button" id="aiem-form-save-btn" class="button button-primary">
						<?php echo $form ? 'Update Form' : 'Create Form'; ?>
					</button>
					<span id="aiem-form-save-result" style="margin-left:10px;font-size:13px"></span>
				</div>
			</div>
		</div>
		<?php
	}

	public function page_email_editor(): void {
		$templates = AIEM_DB::get_email_templates();
		$usage     = AIEM_DB::get_template_usage_counts();
		$new_url   = admin_url( 'admin.php?page=aiem-email-template-edit' );
		$starters  = [
			'blank'        => [ 'Blank',        'welcome-add-page' ],
			'announcement' => [ 'Announcement', 'megaphone' ],
			'product'      => [ 'Product',      'cart' ],
			'newsletter'   => [ 'Newsletter',   'text-page' ],
			'html'         => [ 'Paste HTML',   'editor-code' ],
		];
		?>
		<div class="wrap aiem-wrap">
			<h1>Email Templates <a href="<?php echo esc_url( $new_url ); ?>" class="page-title-action">New template</a></h1>
			<?php $this->show_notice(); ?>

			<div class="aiem-tpl-grid">
				<div class="aiem-tpl-card aiem-tpl-new">
					<h3>New template</h3>
					<p>Start from a layout, or paste your own HTML.</p>
					<?php foreach ( $starters as $key => $starter ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'starter', $key, $new_url ) ); ?>">
							<span class="dashicons dashicons-<?php echo esc_attr( $starter[1] ); ?>" aria-hidden="true"></span>
							<?php echo esc_html( $starter[0] ); ?>
						</a>
					<?php endforeach; ?>
				</div>

				<?php foreach ( $templates as $t ) :
					$edit_url = admin_url( 'admin.php?page=aiem-email-template-edit&template_id=' . (int) $t->id );
					$decoded  = json_decode( (string) $t->blocks, true );
					$is_block = is_array( $decoded ) && ! empty( $decoded );
					$used     = (int) ( $usage[ (int) $t->id ] ?? 0 );
					?>
					<div class="aiem-tpl-card" id="aiem-tpl-row-<?php echo (int) $t->id; ?>">
						<a class="aiem-tpl-thumb" href="<?php echo esc_url( $edit_url ); ?>" aria-label="<?php echo esc_attr( 'Edit ' . $t->name ); ?>">
							<?php // sandbox="" blocks scripts; the thumbnail is display-only. ?>
							<iframe sandbox="" loading="lazy" tabindex="-1" scrolling="no" title="" srcdoc="<?php echo esc_attr( (string) $t->html_content ); ?>"></iframe>
						</a>
						<div class="aiem-tpl-name" title="<?php echo esc_attr( $t->name ); ?>"><?php echo esc_html( $t->name ); ?></div>
						<p class="aiem-tpl-meta">
							<span class="aiem-tpl-kind"><?php echo $is_block ? 'Blocks' : 'HTML'; ?></span>
							<?php
							if ( $used > 0 ) {
								echo esc_html( sprintf( 'Used in %d %s', $used, $used === 1 ? 'campaign' : 'campaigns' ) );
							} else {
								echo esc_html( 'Created ' . date_i18n( 'M j, Y', strtotime( $t->created_at ) ) );
							}
							?>
						</p>
						<div class="aiem-tpl-actions">
							<a href="<?php echo esc_url( $edit_url ); ?>">Edit</a>
							<button type="button" class="button-link aiem-tpl-duplicate" data-id="<?php echo (int) $t->id; ?>">Duplicate</button>
							<button type="button" class="button-link aiem-danger aiem-tpl-delete" data-id="<?php echo (int) $t->id; ?>">Delete</button>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	public function page_email_template_edit(): void {
		$template_id = (int) ( $_GET['template_id'] ?? 0 );
		$template    = $template_id ? AIEM_DB::get_email_template( $template_id ) : null;
		$starter     = sanitize_key( $_GET['starter'] ?? 'blank' );

		$blocks = $template ? json_decode( (string) $template->blocks, true ) : [];
		$boot   = [
			'id'      => $template ? (int) $template->id : 0,
			'blocks'  => is_array( $blocks ) ? $blocks : [],
			'html'    => $template ? (string) $template->html_content : '',
			'starter' => $template ? '' : $starter,
		];
		?>
		<div class="wrap aiem-wrap aiem-ee" id="aiem-ee">
			<h1 class="screen-reader-text"><?php echo $template ? 'Edit email template' : 'New email template'; ?></h1>
			<?php $this->show_notice(); ?>

			<div class="aiem-ee-top">
				<a class="aiem-ee-back" href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-email-editor' ) ); ?>">&larr; Templates</a>
				<input type="text" id="aiem-ee-name" value="<?php echo esc_attr( $template->name ?? '' ); ?>" placeholder="Template name" aria-label="Template name" />
				<span id="aiem-ee-status" class="aiem-ee-status" role="status"></span>
				<span class="aiem-ee-grow"></span>
				<button type="button" class="button" id="aiem-ee-undo" disabled>Undo</button>
				<button type="button" class="button" id="aiem-ee-redo" disabled>Redo</button>
				<button type="button" class="button" id="aiem-ee-code">View HTML</button>
				<button type="button" class="button" id="aiem-ee-test">Send test</button>
				<button type="button" class="button button-primary" id="aiem-ee-save">Save</button>
			</div>

			<div class="aiem-ee-body">
				<div class="aiem-ee-left" id="aiem-ee-palette"></div>

				<div class="aiem-ee-center">
					<div id="aiem-ee-canvas"></div>
					<div id="aiem-ee-codeview" style="display:none">
						<p id="aiem-ee-codenote"></p>
						<div class="aiem-ee-split">
							<textarea id="aiem-ee-source" spellcheck="false" aria-label="Email HTML"></textarea>
							<iframe id="aiem-ee-preview" sandbox="" title="Email preview"></iframe>
						</div>
					</div>
				</div>

				<div class="aiem-ee-right">
					<div class="aiem-ee-tabs">
						<button type="button" class="aiem-ee-tab" data-tab="block">Block</button>
						<button type="button" class="aiem-ee-tab" data-tab="style">Email style</button>
						<button type="button" class="aiem-ee-tab" data-tab="checks">Checks<span id="aiem-ee-check-count" style="display:none"></span></button>
					</div>
					<div id="aiem-ee-panel"></div>
				</div>
			</div>

			<script type="application/json" id="aiem-ee-data"><?php echo wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?></script>
		</div>
		<?php
	}

	public function page_workflows(): void {
		$workflows = AIEM_DB::get_workflows();
		$campaigns = AIEM_DB::get_campaigns();
		$lists     = AIEM_DB::get_lists();

		$trigger_labels = [
			'subscriber_added'        => 'Subscriber Added',
			'subscriber_unsubscribed' => 'Subscriber Unsubscribed',
			'campaign_sent'           => 'Campaign Sent',
			'post_published'          => 'Post Published',
		];
		$categories = get_categories( [ 'hide_empty' => false, 'orderby' => 'name', 'order' => 'ASC' ] );
		?>
		<div class="wrap aiem-wrap">
			<h1>Workflows <button type="button" id="aiem-process-queue-btn" class="button">Process Queue Now</button> <span id="aiem-process-queue-result"></span></h1>
			<?php $this->show_notice(); ?>

			<div class="aiem-two-col">
				<div>
					<h3 id="wf-form-heading">Create Workflow</h3>

					<input type="hidden" id="wf-id" value="0" />
					<input type="text" id="wf-name" class="regular-text" placeholder="e.g. Welcome New Subscriber" style="width:100%;margin-bottom:12px;font-size:15px;padding:8px 10px;" />

					<div class="aiem-wf-section">
						<div class="aiem-wf-section-header"><span>Trigger</span></div>
						<div class="aiem-wf-section-body">
							<label class="aiem-wf-field-label">Trigger <span class="aiem-required">*</span></label>
							<select id="wf-trigger" style="min-width:220px">
								<option value="">— Select trigger —</option>
								<?php foreach ( $trigger_labels as $val => $label ) : ?>
									<option value="<?php echo esc_attr( $val ); ?>"><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p id="wf-trigger-desc" class="description" style="margin-top:6px"></p>
						</div>
					</div>

					<div class="aiem-wf-section">
						<div class="aiem-wf-section-header"><span>Rules</span></div>
						<div class="aiem-wf-section-body">
							<p id="wf-no-rules" class="description" style="margin:0">Select a trigger first to see available rules.</p>

							<div id="wf-category-wrap" style="display:none">
								<div style="margin-bottom:12px">
									<label class="aiem-wf-field-label">Category <span style="font-weight:400;color:#6b7280">(optional)</span></label>
									<select id="wf-category-id" style="min-width:220px">
										<option value="">All categories</option>
										<?php foreach ( $categories as $cat ) : ?>
											<option value="<?php echo (int) $cat->term_id; ?>"><?php echo esc_html( $cat->name ); ?></option>
										<?php endforeach; ?>
									</select>
									<p class="description" style="margin-top:4px">Leave blank to fire for every new post.</p>
								</div>
								<div>
									<label class="aiem-wf-field-label">List <span class="aiem-required">*</span></label>
									<select id="wf-action-list-id" style="min-width:220px">
										<option value="">— Select list —</option>
										<?php foreach ( $lists as $lst ) : ?>
											<option value="<?php echo (int) $lst->id; ?>"><?php echo esc_html( $lst->name ); ?></option>
										<?php endforeach; ?>
									</select>
									<p class="description" style="margin-top:4px">Which subscriber list to notify when a post is published.</p>
								</div>
							</div>

							<div id="wf-filter-campaign-wrap" style="display:none">
								<label class="aiem-wf-field-label">Campaign <span style="font-weight:400;color:#6b7280">(optional)</span></label>
								<select id="wf-filter-campaign-id" style="min-width:220px">
									<option value="0">Any campaign</option>
									<?php foreach ( $campaigns as $c ) : ?>
										<option value="<?php echo (int) $c->id; ?>"><?php echo esc_html( $c->name ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description" style="margin-top:4px">Leave on "Any campaign" to fire for every campaign send.</p>
							</div>
						</div>
					</div>

					<div class="aiem-wf-section">
						<div class="aiem-wf-section-header"><span>Actions</span></div>
						<div class="aiem-wf-section-body">
							<div class="aiem-wf-action-row">
								<div class="aiem-wf-action-label">Email &ndash; Send Email</div>
								<div class="aiem-wf-action-fields">

									<div style="margin-bottom:12px">
										<label class="aiem-wf-field-label">Action <span class="aiem-required">*</span></label>
										<select id="wf-action-type" style="min-width:220px">
											<option value="send_email">Send Email</option>
										</select>
									</div>

									<div style="margin-bottom:12px">
										<label class="aiem-wf-field-label">Send to <span class="aiem-required">*</span></label>
										<input type="text" id="wf-send-to" value="{{EMAIL}}" class="regular-text" style="width:100%" />
										<p class="description" style="margin-top:4px">Use <code>{{EMAIL}}</code> for the subscriber&rsquo;s address, or enter a fixed email address. Multiple addresses separated by commas.</p>
									</div>

									<div style="margin-bottom:12px">
										<label class="aiem-wf-field-label">Email subject <span class="aiem-required">*</span></label>
										<input type="text" id="wf-subject" class="regular-text" style="width:100%" placeholder="e.g. Welcome to {{site_name}}!" />
									</div>

									<div style="margin-bottom:12px">
										<label class="aiem-wf-field-label">Email styling <span class="aiem-required">*</span></label>
										<select id="wf-email-styling" style="min-width:220px">
											<option value="none">None</option>
											<option value="default">Default template</option>
										</select>
										<p class="description" style="margin-top:4px">Select which style to use when formatting the email.</p>
									</div>

									<div style="margin-bottom:12px">
										<label class="aiem-wf-field-label">Email content <span class="aiem-required">*</span></label>
										<textarea id="wf-email-content" rows="8" style="width:100%;font-family:monospace;font-size:12px;line-height:1.5" placeholder="Enter email HTML or plain text…"></textarea>
										<p class="description" id="wf-content-vars" style="margin-top:4px">Variables: <code>{{first_name}}</code> <code>{{last_name}}</code> <code>{{email}}</code> <code>{{site_name}}</code> <code>{{site_url}}</code> <code>{{DATE}}</code></p>
									</div>

									<div>
										<label class="aiem-wf-field-label">Delay</label>
										<div style="display:flex;gap:6px;align-items:center">
											<input type="number" id="wf-delay-value" value="0" min="0" class="small-text" />
											<select id="wf-delay-unit">
												<option value="minutes">Minutes</option>
												<option value="hours">Hours</option>
												<option value="days">Days</option>
											</select>
										</div>
										<p class="description" style="margin-top:4px">0 = send immediately after trigger fires.</p>
									</div>

								</div>
							</div>
						</div>
					</div>

					<div style="margin-top:4px;display:flex;align-items:center;gap:10px;flex-wrap:wrap">
						<button type="button" id="wf-save-btn" class="button button-primary">Create Workflow</button>
						<button type="button" id="wf-cancel-btn" class="button" style="display:none">Cancel</button>
						<span id="wf-save-result" style="font-size:13px;"></span>
					</div>
				</div>

				<div>
					<h3>Active Workflows</h3>
					<?php if ( empty( $workflows ) ) : ?>
						<p>No workflows yet. Create one on the left.</p>
					<?php else : ?>
					<table class="wp-list-table widefat fixed striped aiem-table">
						<thead>
							<tr><th>Name</th><th>Trigger</th><th>Subject</th><th>Delay</th><th>Status</th><th>Actions</th></tr>
						</thead>
						<tbody>
						<?php foreach ( $workflows as $wf ) : ?>
							<tr id="wf-row-<?php echo (int) $wf->id; ?>">
								<td><strong><?php echo esc_html( $wf->name ); ?></strong></td>
								<td>
									<?php
									echo esc_html( $trigger_labels[ $wf->trigger_type ] ?? $wf->trigger_type );
									if ( $wf->trigger_type === 'post_published' ) {
										$cfg    = json_decode( $wf->trigger_config ?? '{}', true );
										$cat_id = (int) ( $cfg['category_id'] ?? 0 );
										if ( $cat_id ) {
											$cat = get_category( $cat_id );
											echo ' <span style="color:#6b7280;font-size:12px">(' . esc_html( $cat->name ?? "cat #{$cat_id}" ) . ')</span>';
										} else {
											echo ' <span style="color:#6b7280;font-size:12px">(all categories)</span>';
										}
									} elseif ( $wf->trigger_type === 'campaign_sent' ) {
										$cfg             = json_decode( $wf->trigger_config ?? '{}', true );
										$filter_campaign = (int) ( $cfg['filter_campaign_id'] ?? 0 );
										if ( $filter_campaign ) {
											$fc = AIEM_DB::get_campaign( $filter_campaign );
											echo ' <span style="color:#6b7280;font-size:12px">(' . esc_html( $fc->name ?? "campaign #{$filter_campaign}" ) . ')</span>';
										} else {
											echo ' <span style="color:#6b7280;font-size:12px">(any campaign)</span>';
										}
									}
									?>
								</td>
								<td><?php echo esc_html( $wf->action_subject ?: '—' ); ?></td>
								<td>
									<?php if ( (int) $wf->delay_value > 0 ) : ?>
										<?php echo (int) $wf->delay_value; ?> <?php echo esc_html( $wf->delay_unit ); ?>
									<?php else : ?>
										Immediate
									<?php endif; ?>
								</td>
								<td>
									<span class="aiem-badge aiem-status-<?php echo $wf->status === 'active' ? 'subscribed' : 'unsubscribed'; ?>">
										<?php echo esc_html( $wf->status ); ?>
									</span>
								</td>
								<td>
									<button type="button" class="button-link aiem-wf-edit" data-wf="<?php echo esc_attr( wp_json_encode( [
										'id'                   => (int) $wf->id,
										'name'                 => $wf->name,
										'trigger_type'         => $wf->trigger_type,
										'trigger_config'       => json_decode( $wf->trigger_config ?? '{}', true ),
										'action_send_to'       => $wf->action_send_to,
										'action_subject'       => $wf->action_subject,
										'action_content'       => $wf->action_content,
										'action_email_styling' => $wf->action_email_styling,
										'action_list_id'       => (int) $wf->action_list_id,
										'delay_value'          => (int) $wf->delay_value,
										'delay_unit'           => $wf->delay_unit,
									] ) ); ?>">Edit</button>
									&nbsp;|&nbsp;
									<button type="button" class="button-link aiem-wf-toggle" data-id="<?php echo (int) $wf->id; ?>" data-status="<?php echo esc_attr( $wf->status ); ?>">
										<?php echo $wf->status === 'active' ? 'Pause' : 'Activate'; ?>
									</button>
									&nbsp;|&nbsp;
									<button type="button" class="button-link aiem-danger aiem-wf-delete" data-id="<?php echo (int) $wf->id; ?>">Delete</button>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	public function page_logs(): void {
		$event_filter = sanitize_text_field( wp_unslash( $_GET['event_type'] ?? '' ) );
		$search       = trim( sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ) );
		$page         = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
		$per_page     = 50;
		$logs         = AIEM_DB::get_logs( $event_filter, $page, $per_page, $search );
		$total        = AIEM_DB::count_logs( $event_filter, $search );

		$event_types = [
			''                  => 'All Events',
			'subscribe'         => 'Subscribe',
			'confirm'           => 'Confirm',
			'confirm_email'     => 'Confirmation Email',
			'campaign_skipped'  => 'Campaign Skipped',
			'unsubscribe'       => 'Unsubscribe',
			'open'              => 'Open',
			'click'             => 'Click',
			'send'              => 'Send',
			'send_failed'       => 'Send Failed',
			'bounce'            => 'Bounce',
			'workflow_queued'   => 'Workflow Queued',
			'workflow_sent'     => 'Workflow Sent',
			'workflow_failed'   => 'Workflow Failed',
			'cron_check'        => 'Cron: Check Scheduled',
			'cron_batch'        => 'Cron: Process Batch',
		];
		?>
		<div class="wrap aiem-wrap">
			<h1>Logs</h1>

			<form method="get" class="aiem-toolbar">
				<input type="hidden" name="page" value="aiem-logs" />
				<label for="aiem-log-filter">Event</label>
				<select name="event_type" id="aiem-log-filter" onchange="this.form.submit()">
					<?php foreach ( $event_types as $val => $label ) : ?>
						<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $event_filter, $val ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<label for="aiem-log-search" class="screen-reader-text">Search logs</label>
				<input type="search" name="s" id="aiem-log-search" value="<?php echo esc_attr( $search ); ?>" placeholder="Email, campaign or error" />
				<button type="submit" class="button">Search</button>
				<?php if ( $search !== '' ) : ?>
					<a href="<?php echo esc_url( add_query_arg( [ 'page' => 'aiem-logs', 'event_type' => $event_filter ], admin_url( 'admin.php' ) ) ); ?>">Clear</a>
				<?php endif; ?>
				<span><?php echo number_format( $total ); ?> entries</span>
			</form>

			<?php if ( empty( $logs ) ) : ?>
				<p><?php echo $search !== '' || $event_filter !== '' ? 'No matching log entries.' : 'No log entries yet.'; ?></p>
			<?php else : ?>
			<table class="wp-list-table widefat fixed striped aiem-table">
				<thead>
					<tr>
						<th style="width:140px">Event</th>
						<th>Subscriber</th>
						<th>Campaign</th>
						<th>Details</th>
						<th style="width:60px">IP</th>
						<th style="width:160px">Time</th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $logs as $log ) :
					$details = json_decode( $log->details, true );
					unset( $details['subscriber_id'], $details['campaign_id'], $details['send_id'] );
				?>
					<tr>
						<td><?php echo $this->event_badge( $log->event_type ); ?></td>
						<td><?php echo esc_html( $log->subscriber_email ?? '—' ); ?></td>
						<td><?php echo esc_html( $log->campaign_name ?? '—' ); ?></td>
						<td style="font-size:12px;color:#6b7280">
							<?php if ( ! empty( $details ) ) :
								$parts = [];
								foreach ( $details as $k => $v ) {
									if ( is_scalar( $v ) ) {
										$parts[] = esc_html( $k ) . ': ' . esc_html( $v );
									}
								}
								echo implode( ', ', $parts );
							endif; ?>
						</td>
						<td style="font-size:11px;color:#9ca3af"><?php echo esc_html( $log->ip_address ); ?></td>
						<td style="font-size:12px;color:#6b7280"><?php echo esc_html( $log->created_at ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php $this->pagination( $total, $per_page, $page, array_filter( [ 'page' => 'aiem-logs', 'event_type' => $event_filter, 's' => $search ] ) ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	public function page_campaigns(): void {
		$campaigns = AIEM_DB::get_campaigns();
		$lists     = AIEM_DB::get_lists();
		?>
		<div class="wrap aiem-wrap">
			<h1>Campaigns <a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-campaign-edit' ) ); ?>" class="page-title-action">+ New Campaign</a></h1>
			<?php $this->show_notice(); ?>

			<?php if ( empty( $campaigns ) ) : ?>
				<p>No campaigns yet. <a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-campaign-edit' ) ); ?>">Create your first campaign</a>.</p>
			<?php else : ?>
			<table class="wp-list-table widefat fixed striped aiem-table">
				<thead>
					<tr>
						<th>Name</th><th>Subject</th><th>List</th><th>Status</th><th>Scheduled For</th><th>Created</th><th>Actions</th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $campaigns as $c ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $c->name ); ?></strong></td>
						<td><?php echo esc_html( $c->subject ); ?></td>
						<td><?php echo esc_html( $c->list_name ?? '—' ); ?></td>
						<td><span class="aiem-badge aiem-status-<?php echo esc_attr( $c->status ); ?>"><?php echo esc_html( $c->status ); ?></span></td>
						<td style="white-space:nowrap;color:#374151;font-size:13px">
							<?php
							if ( $c->status === 'scheduled' && ! empty( $c->scheduled_at ) ) {
								$ts = ( new DateTimeImmutable( $c->scheduled_at, wp_timezone() ) )->getTimestamp();
								echo esc_html( wp_date( 'M j, Y g:i a', $ts ) );
								if ( $ts < time() ) {
									echo ' <span style="color:#ef4444;font-size:11px">(overdue)</span>';
								}
							} else {
								echo '—';
							}
							?>
						</td>
						<td><?php echo esc_html( date( 'M j, Y', strtotime( $c->created_at ) ) ); ?></td>
						<td>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-campaign-edit&campaign_id=' . $c->id ) ); ?>">Edit</a>
							&nbsp;|&nbsp;
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-reports&campaign_id=' . $c->id ) ); ?>">Report</a>
							&nbsp;|&nbsp;
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aiem_duplicate_campaign&campaign_id=' . $c->id ), 'aiem_duplicate_campaign_' . $c->id ) ); ?>">Duplicate</a>
							<?php if ( $c->status === 'scheduled' ) : ?>
							&nbsp;|&nbsp;
							<a href="#" class="aiem-send-now-link" data-campaign="<?php echo (int) $c->id; ?>">Send Now</a>
							<?php endif; ?>
							<?php if ( $c->status === 'sending' ) : ?>
							&nbsp;|&nbsp;
							<a href="#" class="aiem-stop-link aiem-danger" data-campaign="<?php echo (int) $c->id; ?>">Stop</a>
							<?php endif; ?>
							<?php if ( in_array( $c->status, [ 'sent', 'sending' ], true ) ) : ?>
							&nbsp;|&nbsp;
							<a href="#" class="aiem-resend-link" data-campaign="<?php echo (int) $c->id; ?>">Re-send</a>
							<?php endif; ?>
							&nbsp;|&nbsp;
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aiem_delete_campaign&campaign_id=' . $c->id ), 'aiem_delete_campaign_' . $c->id ) ); ?>"
							   onclick="return confirm('Delete this campaign?');" class="aiem-danger">Delete</a>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>
		</div>
		<?php
	}

	public function page_campaign_edit(): void {
		$campaign_id   = (int) ( $_GET['campaign_id'] ?? 0 );
		$campaign      = $campaign_id ? AIEM_DB::get_campaign( $campaign_id ) : null;
		$lists         = AIEM_DB::get_lists();
		$segments      = AIEM_DB::get_segments();
		$templates     = AIEM_DB::get_email_templates();
		$segment_id    = (int) ( $campaign->segment_id ?? 0 );
		$audience_mode = $segment_id ? 'segment' : 'list';
		$woo_active    = function_exists( 'wc_get_products' );
		?>
		<div class="wrap aiem-wrap">
			<h1>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-campaigns' ) ); ?>" class="aiem-back">&larr; Campaigns</a>
				<?php echo $campaign ? 'Edit Campaign: ' . esc_html( $campaign->name ) : 'New Campaign'; ?>
			</h1>
			<?php $this->show_notice(); ?>

			<div class="aiem-campaign-editor">
				<div class="aiem-campaign-main">
					<table class="form-table aiem-form-table">
						<tr>
							<th>Campaign Name</th>
							<td><input type="text" id="aiem-name" class="regular-text" value="<?php echo esc_attr( $campaign->name ?? '' ); ?>" /></td>
						</tr>
						<tr>
							<th>Subject Line</th>
							<td><input type="text" id="aiem-subject" class="regular-text" value="<?php echo esc_attr( $campaign->subject ?? '' ); ?>" /></td>
						</tr>
						<tr>
							<th>Preview Text</th>
							<td>
								<input type="text" id="aiem-preheader" class="regular-text" value="<?php echo esc_attr( $campaign->preheader ?? '' ); ?>" placeholder="Short summary shown in inbox before opening…" style="width:100%;max-width:500px;" />
								<p class="description">Appears after the subject line in most email clients. Keep under 100 characters.</p>
							</td>
						</tr>
						<tr>
							<th>Audience</th>
							<td>
								<div style="margin-bottom:8px">
									<label style="margin-right:16px;font-weight:normal">
										<input type="radio" name="aiem-audience-mode" value="list" <?php checked( $audience_mode, 'list' ); ?> />
										All subscribers in list
									</label>
									<label style="font-weight:normal">
										<input type="radio" name="aiem-audience-mode" value="segment" <?php checked( $audience_mode, 'segment' ); ?> />
										Segment
									</label>
								</div>
								<div id="aiem-list-wrap" <?php echo $audience_mode === 'segment' ? 'style="display:none"' : ''; ?>>
									<select id="aiem-list-id">
										<option value="">— Select List —</option>
										<?php foreach ( $lists as $l ) : ?>
											<option value="<?php echo (int) $l->id; ?>" <?php selected( (int) ( $campaign->list_id ?? 0 ), (int) $l->id ); ?>>
												<?php echo esc_html( $l->name ); ?> (<?php echo (int) $l->subscriber_count; ?> subscribers)
											</option>
										<?php endforeach; ?>
									</select>
								</div>
								<div id="aiem-segment-wrap" <?php echo $audience_mode === 'list' ? 'style="display:none"' : ''; ?>>
									<select id="aiem-segment-id">
										<option value="">— Select Segment —</option>
										<?php foreach ( $segments as $seg ) : ?>
											<option value="<?php echo (int) $seg->id; ?>" <?php selected( (int) ( $campaign->segment_id ?? 0 ), (int) $seg->id ); ?>>
												<?php echo esc_html( $seg->name ); ?> (<?php echo esc_html( $seg->list_name ?? '' ); ?>)
											</option>
										<?php endforeach; ?>
									</select>
									<?php if ( empty( $segments ) ) : ?>
										<p class="description" style="margin-top:4px"><a href="<?php echo esc_url( admin_url('admin.php?page=aiem-audience') ); ?>">Create a segment first</a></p>
									<?php endif; ?>
								</div>
							</td>
						</tr>
						<tr>
							<th>From Name</th>
							<td><input type="text" id="aiem-from-name" class="regular-text" value="<?php echo esc_attr( $campaign->from_name ?? get_bloginfo( 'name' ) ); ?>" /></td>
						</tr>
						<tr>
							<th>From Email</th>
							<td><input type="email" id="aiem-from-email" class="regular-text" value="<?php echo esc_attr( $campaign->from_email ?? get_option( 'admin_email' ) ); ?>" /></td>
						</tr>
					</table>

					<div class="aiem-ai-box">
						<h3>AI Content Generator</h3>
						<p>Describe what this email should accomplish, and AI will generate the HTML content.</p>
						<textarea id="aiem-ai-prompt" rows="4" class="large-text" placeholder="e.g. Promote our summer sale with 20% off all products. Create urgency. Target existing customers."><?php echo esc_textarea( $campaign->ai_prompt ?? '' ); ?></textarea>
						<?php if ( $woo_active ) :
							$woo_cats        = AIEM_WooCommerce::get_product_categories();
							$woo_tags_list   = AIEM_WooCommerce::get_product_tags();
							$camp_cat_ids    = json_decode( $campaign->woo_category_ids ?? '[]', true ) ?: [];
							$camp_tag_ids    = json_decode( $campaign->woo_tag_ids ?? '[]', true ) ?: [];
							$global_cat_ids  = json_decode( get_option( 'aiem_woo_categories', '[]' ), true ) ?: [];
							$global_tag_ids  = json_decode( get_option( 'aiem_woo_tags', '[]' ), true ) ?: [];
						?>
							<label class="aiem-checkbox">
								<input type="checkbox" id="aiem-use-woo" checked />
								Include WooCommerce products (up to <?php echo (int) get_option( 'aiem_product_count', 5 ); ?>; upcoming events by date first, past events skipped<?php echo AIEM_WooCommerce::upcoming_only() ? ', undated products left out' : ''; ?>)
							</label>
							<div id="aiem-woo-filters" style="margin-top:10px;padding:10px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:4px;display:flex;gap:24px;flex-wrap:wrap;">
								<?php if ( $woo_cats ) : ?>
								<div>
									<label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:4px">
										Filter by category
										<?php if ( $global_cat_ids ) : ?>
											<span style="font-weight:400;color:#6b7280">(global: <?php
												$names = [];
												foreach ( $woo_cats as $t ) {
													if ( in_array( (int) $t->term_id, array_map( 'intval', $global_cat_ids ), true ) ) $names[] = esc_html( $t->name );
												}
												echo implode( ', ', $names );
											?>)</span>
										<?php endif; ?>
									</label>
									<select id="aiem-woo-category-ids" multiple size="4" style="min-width:180px">
										<?php foreach ( $woo_cats as $term ) : ?>
											<option value="<?php echo (int) $term->term_id; ?>" <?php echo in_array( (int) $term->term_id, array_map( 'intval', $camp_cat_ids ), true ) ? 'selected' : ''; ?>>
												<?php echo esc_html( $term->name ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p style="font-size:11px;color:#9ca3af;margin:3px 0 0">Override global default. None = use global.</p>
								</div>
								<?php endif; ?>
								<?php if ( $woo_tags_list ) : ?>
								<div>
									<label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:4px">
										Filter by tag
										<?php if ( $global_tag_ids ) : ?>
											<span style="font-weight:400;color:#6b7280">(global: <?php
												$names = [];
												foreach ( $woo_tags_list as $t ) {
													if ( in_array( (int) $t->term_id, array_map( 'intval', $global_tag_ids ), true ) ) $names[] = esc_html( $t->name );
												}
												echo implode( ', ', $names );
											?>)</span>
										<?php endif; ?>
									</label>
									<select id="aiem-woo-tag-ids" multiple size="4" style="min-width:180px">
										<?php foreach ( $woo_tags_list as $term ) : ?>
											<option value="<?php echo (int) $term->term_id; ?>" <?php echo in_array( (int) $term->term_id, array_map( 'intval', $camp_tag_ids ), true ) ? 'selected' : ''; ?>>
												<?php echo esc_html( $term->name ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p style="font-size:11px;color:#9ca3af;margin:3px 0 0">Override global default. None = use global.</p>
								</div>
								<?php endif; ?>
							</div>
						<?php endif; ?>
						<br />
						<button type="button" id="aiem-generate-btn" class="button button-primary">Generate with AI</button>
						<button type="button" id="aiem-regen-subject-btn" class="button" style="margin-left:8px;" title="Regenerate subject &amp; preview text only — leaves email body untouched">↻ Subject &amp; Preview Only</button>
						<span id="aiem-generate-spinner" class="aiem-spinner" style="display:none;"></span>
						<span id="aiem-generate-status"></span>
					</div>

					<div class="aiem-editor-box">
						<?php if ( ! empty( $templates ) ) : ?>
						<div style="margin-bottom:12px;display:flex;align-items:center;gap:8px;padding-bottom:12px;border-bottom:1px solid #e5e7eb">
							<label style="font-size:13px;font-weight:600;color:#374151;white-space:nowrap">Load from Email Editor:</label>
							<select id="aiem-load-template" style="min-width:200px">
								<option value="">— Select template —</option>
								<?php foreach ( $templates as $t ) : ?>
									<option value="<?php echo (int) $t->id; ?>" data-html="<?php echo esc_attr( $t->html_content ); ?>" <?php selected( $campaign ? (int) $campaign->template_id : 0, (int) $t->id ); ?>>
										<?php echo esc_html( $t->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<button type="button" id="aiem-apply-template" class="button">Load</button>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-email-editor' ) ); ?>" style="font-size:12px;color:#6b7280">Open Email Editor →</a>
						</div>
						<?php else : ?>
						<p style="margin-bottom:12px;padding-bottom:12px;border-bottom:1px solid #e5e7eb;font-size:13px;color:#6b7280">
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-email-editor' ) ); ?>">Build a template in Email Editor</a> and load it here.
						</p>
						<?php endif; ?>

						<h3>Email HTML Content</h3>
						<p class="description">Edit the generated HTML, or write your own. Placeholders: <code>{{content}}</code>, <code>{{unsubscribe_url}}</code>, <code>{{site_name}}</code></p>
						<textarea id="aiem-html-content" rows="20" class="large-text code aiem-html-editor"><?php echo esc_textarea( $campaign->html_content ?? '' ); ?></textarea>

						<div style="margin-top:10px">
							<button type="button" id="aiem-preview-btn" class="button">Preview</button>
						</div>
						<div id="aiem-preview-container" style="display:none;margin-top:8px">
							<iframe id="aiem-preview-frame" style="width:100%;height:500px;border:1px solid #ddd;border-radius:4px;"></iframe>
						</div>
					</div>

					<div class="aiem-action-bar">
						<button type="button" id="aiem-save-btn" class="button button-secondary">Save Draft</button>
						<button type="button" id="aiem-test-send-btn" class="button">Send Test Email</button>
						<button type="button" id="aiem-send-btn" class="button button-primary">Send Now</button>
						<span class="aiem-schedule-wrap">
							<input type="datetime-local" id="aiem-scheduled-at" value="<?php echo esc_attr( ! empty( $campaign->scheduled_at ) ? ( new DateTimeImmutable( $campaign->scheduled_at, wp_timezone() ) )->format( 'Y-m-d\TH:i' ) : '' ); ?>" />
							<button type="button" id="aiem-schedule-btn" class="button">Schedule</button>
						</span>
						<span class="aiem-recur-wrap" style="margin-left:12px;">
							<label for="aiem-recur-schedule" style="font-size:13px;color:#374151;margin-right:4px;">Repeat:</label>
							<select id="aiem-recur-schedule">
								<option value="" <?php selected( $campaign->recur_schedule ?? '', '' ); ?>>None</option>
								<option value="daily" <?php selected( $campaign->recur_schedule ?? '', 'daily' ); ?>>Daily</option>
								<option value="weekly" <?php selected( $campaign->recur_schedule ?? '', 'weekly' ); ?>>Weekly</option>
								<option value="monthly" <?php selected( $campaign->recur_schedule ?? '', 'monthly' ); ?>>Monthly</option>
							</select>
						</span>
					</div>
					<div id="aiem-action-result"></div>
				</div>
			</div>

			<input type="hidden" id="aiem-campaign-id" value="<?php echo $campaign_id; ?>" />
		</div>
		<?php
	}

	public function page_audience(): void {
		$list_id = (int) ( $_GET['list_id'] ?? 0 );
		$lists   = AIEM_DB::get_lists();

		if ( $list_id ) {
			// Drill-down: subscribers for a specific list
			$current_list = null;
			foreach ( $lists as $l ) {
				if ( (int) $l->id === $list_id ) {
					$current_list = $l;
					break;
				}
			}
			$search      = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
			$total_all   = AIEM_DB::count_subscribers( $list_id, '' );
			$total       = $search !== '' ? AIEM_DB::count_subscribers_search( $list_id, $search ) : $total_all;
			$last_page   = max( 1, (int) ceil( $total / 50 ) );
			$page        = min( $last_page, max( 1, (int) ( $_GET['paged'] ?? 1 ) ) );
			$orderby     = sanitize_key( $_GET['orderby'] ?? '' );
			$orderby     = isset( AIEM_DB::subscriber_sort_columns()[ $orderby ] ) ? $orderby : '';
			$order       = ( $_GET['order'] ?? '' ) === 'asc' ? 'asc' : 'desc';
			$subscribers = AIEM_DB::get_subscribers( $list_id, $page, 50, '', $search, $orderby, $order );
			$keep        = array_filter( [ 'page' => 'aiem-audience', 'list_id' => $list_id, 's' => $search, 'orderby' => $orderby, 'order' => $orderby ? $order : '' ] );
			// Column header: click to sort, click again to reverse. Dates
			// start newest first, text A to Z.
			$sort_th = function ( string $key, string $label ) use ( $orderby, $order, $keep ): string {
				$first  = in_array( $key, [ 'subscribed', 'last_open', 'last_click' ], true ) ? 'desc' : 'asc';
				$active = $orderby === $key;
				$next   = $active ? ( $order === 'asc' ? 'desc' : 'asc' ) : $first;
				$url    = add_query_arg( array_merge( $keep, [ 'orderby' => $key, 'order' => $next ] ), admin_url( 'admin.php' ) );
				$arrow  = $active ? ( $order === 'asc' ? ' ▲' : ' ▼' ) : '';
				$aria   = $active ? ( $order === 'asc' ? 'ascending' : 'descending' ) : 'none';
				return '<th aria-sort="' . $aria . '"><a class="aiem-sort' . ( $active ? ' is-active' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '<span class="aiem-sort-arrow">' . $arrow . '</span></a></th>';
			};
			?>
			<div class="wrap aiem-wrap">
				<h1>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-audience' ) ); ?>" class="aiem-back">&larr; Lists</a>
					<?php echo esc_html( $current_list->name ?? 'List' ); ?>
					<span class="aiem-h1-meta"><?php echo number_format( $total_all ); ?> subscribers</span>
				</h1>
				<?php $this->show_notice(); ?>

				<div class="aiem-row">
					<div class="aiem-col aiem-col-actions">
						<div id="aiem-import-box">
							<strong>Import CSV</strong>
							<input type="file" id="aiem-import-file" accept=".csv" />
							<button type="button" id="aiem-import-btn" class="button" data-list-id="<?php echo $list_id; ?>">Import</button>
							<span id="aiem-import-result"></span>
						</div>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'aiem_export_subscribers' ); ?>
							<input type="hidden" name="action" value="aiem_export_subscribers" />
							<input type="hidden" name="list_id" value="<?php echo $list_id; ?>" />
							<button type="submit" class="button">Export CSV</button>
						</form>

						<div id="aiem-add-subscriber-box">
							<strong>Add Subscriber</strong>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'aiem_add_subscriber' ); ?>
								<input type="hidden" name="action" value="aiem_add_subscriber" />
								<input type="hidden" name="list_id" value="<?php echo $list_id; ?>" />
								<input type="text" name="first_name" placeholder="First name" class="small-text" />
								<input type="text" name="last_name" placeholder="Last name" class="small-text" />
								<input type="email" name="email" placeholder="Email address" class="regular-text" required />
								<button type="submit" class="button">Add</button>
							</form>
						</div>
					</div>
				</div>

				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="aiem-search-bar" role="search">
					<input type="hidden" name="page" value="aiem-audience" />
					<input type="hidden" name="list_id" value="<?php echo (int) $list_id; ?>" />
					<label for="aiem-sub-search" class="screen-reader-text">Search subscribers</label>
					<?php if ( $orderby ) : ?>
						<input type="hidden" name="orderby" value="<?php echo esc_attr( $orderby ); ?>" />
						<input type="hidden" name="order" value="<?php echo esc_attr( $order ); ?>" />
					<?php endif; ?>
					<input type="search" id="aiem-sub-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Search email or name" class="regular-text" />
					<button type="submit" class="button">Search</button>
					<?php if ( $search !== '' ) : ?>
						<span class="aiem-search-meta">
							<?php echo esc_html( sprintf( '%s %s for “%s”', number_format( $total ), $total === 1 ? 'match' : 'matches', $search ) ); ?>
							· <a href="<?php echo esc_url( add_query_arg( array_diff_key( $keep, [ 's' => 1 ] ), admin_url( 'admin.php' ) ) ); ?>">Clear</a>
						</span>
					<?php endif; ?>
				</form>

				<?php if ( ! empty( $subscribers ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="aiem-bulk-form">
					<?php wp_nonce_field( 'aiem_bulk_subscribers' ); ?>
					<input type="hidden" name="action" value="aiem_bulk_subscribers" />
					<input type="hidden" name="list_id" value="<?php echo $list_id; ?>" />
					<?php foreach ( array_diff_key( $keep, [ 'page' => 1, 'list_id' => 1 ] ) + ( $page > 1 ? [ 'paged' => $page ] : [] ) as $k => $v ) : ?>
						<input type="hidden" name="view_<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>" />
					<?php endforeach; ?>

					<div class="aiem-bulk-bar">
						<select name="bulk_action">
							<option value="">— Bulk action —</option>
							<option value="unsubscribe">Unsubscribe selected</option>
							<option value="reactivate">Reactivate selected (inactive only)</option>
							<option value="delete">Delete selected</option>
						</select>
						<button type="submit" class="button" id="aiem-bulk-apply">Apply</button>
					</div>

					<table class="wp-list-table widefat fixed striped aiem-table">
						<thead>
							<tr>
								<th style="width:32px"><input type="checkbox" id="aiem-select-all" /></th>
								<?php
								foreach ( [ 'email' => 'Email', 'name' => 'Name', 'status' => 'Status', 'source' => 'Source', 'subscribed' => 'Subscribed', 'last_open' => 'Last Open', 'last_click' => 'Last Click' ] as $key => $label ) {
									echo $sort_th( $key, $label ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $sort_th
								}
								?>
								<th>Actions</th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $subscribers as $s ) : ?>
							<tr>
								<td><input type="checkbox" name="subscriber_ids[]" value="<?php echo (int) $s->id; ?>" class="aiem-sub-cb" /></td>
								<td><?php echo esc_html( $s->email ); ?></td>
								<td><?php echo esc_html( trim( $s->first_name . ' ' . $s->last_name ) ); ?></td>
								<td><span class="aiem-badge aiem-status-<?php echo esc_attr( $s->status ); ?>"><?php echo esc_html( $s->status ); ?></span></td>
								<td><?php echo esc_html( $s->source ); ?></td>
								<td><?php echo esc_html( $s->subscribed_at ? date( 'M j, Y', strtotime( $s->subscribed_at ) ) : '—' ); ?></td>
								<td><?php echo esc_html( $s->last_opened_at ? date( 'M j, Y', strtotime( $s->last_opened_at ) ) : '—' ); ?></td>
								<td><?php echo esc_html( $s->last_clicked_at ? date( 'M j, Y', strtotime( $s->last_clicked_at ) ) : '—' ); ?></td>
								<td>
									<button type="button" class="button-link aiem-danger aiem-delete-subscriber" data-id="<?php echo (int) $s->id; ?>">Delete</button>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</form>
				<?php $this->pagination( $total, 50, $page, $keep ); ?>
				<?php elseif ( $search !== '' ) : ?>
					<p>No subscribers match “<?php echo esc_html( $search ); ?>”.</p>
				<?php else : ?>
					<p>No subscribers on this list yet.</p>
				<?php endif; ?>
			</div>
			<?php
		} else {
			// Lists management view
			$segments = AIEM_DB::get_segments();
			?>
			<div class="wrap aiem-wrap">
				<h1>Audience</h1>
				<?php $this->show_notice(); ?>

				<div class="aiem-two-col">
					<div>
						<h3>Create New List</h3>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'aiem_save_list' ); ?>
							<input type="hidden" name="action" value="aiem_save_list" />
							<table class="form-table">
								<tr><th>Name</th><td><input type="text" name="list_name" class="regular-text" required /></td></tr>
								<tr><th>Description</th><td><textarea name="list_description" rows="3" class="regular-text"></textarea></td></tr>
							</table>
							<p><button type="submit" class="button button-primary">Create List</button></p>
						</form>
					</div>

					<div>
						<h3>Lists</h3>
						<?php if ( empty( $lists ) ) : ?>
							<p>No lists yet. Create one to get started.</p>
						<?php else : ?>
						<table class="wp-list-table widefat fixed striped aiem-table">
							<thead><tr><th>Name</th><th>Subscribers</th><th>Created</th><th>Actions</th></tr></thead>
							<tbody>
							<?php foreach ( $lists as $l ) : ?>
								<tr>
									<td>
										<strong><a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-audience&list_id=' . $l->id ) ); ?>"><?php echo esc_html( $l->name ); ?></a></strong>
										<?php if ( $l->description ) : ?>
											<br/><small><?php echo esc_html( $l->description ); ?></small>
										<?php endif; ?>
									</td>
									<td><?php echo (int) $l->subscriber_count; ?></td>
									<td><?php echo esc_html( date( 'M j, Y', strtotime( $l->created_at ) ) ); ?></td>
									<td>
										<a href="<?php echo esc_url( admin_url( 'admin.php?page=aiem-audience&list_id=' . $l->id ) ); ?>">View</a>
										&nbsp;|&nbsp;
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=aiem_delete_list&list_id=' . $l->id ), 'aiem_delete_list_' . $l->id ) ); ?>"
										   onclick="return confirm('Delete list and ALL subscribers?');" class="aiem-danger">Delete</a>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<?php endif; ?>
					</div>
				</div>

				<h2>Segments</h2>
				<div class="aiem-two-col">
					<div>
						<h3>Create Segment</h3>

						<input type="hidden" id="seg-id" value="0" />

						<div class="aiem-panel" style="margin-bottom:0">
							<div style="margin-bottom:12px">
								<label class="aiem-wf-field-label">Segment Name <span class="aiem-required">*</span></label>
								<input type="text" id="seg-name" class="regular-text" style="width:100%" placeholder="e.g. Active Openers" />
							</div>

							<div style="margin-bottom:16px">
								<label class="aiem-wf-field-label">List <span class="aiem-required">*</span></label>
								<select id="seg-list-id" style="min-width:220px">
									<option value="">— Select list —</option>
									<?php foreach ( $lists as $l ) : ?>
										<option value="<?php echo (int) $l->id; ?>"><?php echo esc_html( $l->name ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>

							<div style="margin-bottom:12px">
								<label class="aiem-wf-field-label">Conditions</label>
								<div id="seg-conditions"></div>
								<button type="button" id="seg-add-condition" class="button" style="margin-top:6px">+ Add Condition</button>
							</div>

							<div style="margin-bottom:16px;padding:10px 14px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;font-size:13px;">
								<span id="seg-preview-text" style="color:#6b7280">Set a list and click Preview to count matching subscribers.</span>
								<button type="button" id="seg-preview-btn" class="button button-small" style="margin-left:10px">Preview</button>
							</div>

							<button type="button" id="seg-save-btn" class="button button-primary">Create Segment</button>
							<span id="seg-save-result" style="margin-left:10px;font-size:13px;"></span>
						</div>
					</div>

					<div>
						<h3>Saved Segments</h3>
						<?php if ( empty( $segments ) ) : ?>
							<p>No segments yet. Create one on the left.</p>
						<?php else : ?>
						<table class="wp-list-table widefat fixed striped aiem-table">
							<thead>
								<tr><th>Name</th><th>List</th><th>Conditions</th><th>Actions</th></tr>
							</thead>
							<tbody>
							<?php foreach ( $segments as $seg ) :
								$filters = json_decode( $seg->filters, true ) ?: [];
								$condition_summaries = [];
								$eng_labels = [
									'opened_any'   => 'Has opened any campaign',
									'never_opened' => 'Has never opened',
									'clicked_any'  => 'Has clicked any campaign',
									'never_clicked'=> 'Has never clicked',
								];
								foreach ( $filters as $f ) {
									switch ( $f['type'] ?? '' ) {
										case 'status':
											$condition_summaries[] = 'Status = ' . esc_html( $f['value'] ?? '' );
											break;
										case 'engagement':
											$condition_summaries[] = esc_html( $eng_labels[ $f['operator'] ?? '' ] ?? ( $f['operator'] ?? '' ) );
											break;
										case 'subscribed_after':
											$condition_summaries[] = 'Subscribed after ' . esc_html( $f['value'] ?? '' );
											break;
										case 'subscribed_before':
											$condition_summaries[] = 'Subscribed before ' . esc_html( $f['value'] ?? '' );
											break;
									}
								}
							?>
								<tr id="seg-row-<?php echo (int) $seg->id; ?>">
									<td><strong><?php echo esc_html( $seg->name ); ?></strong></td>
									<td><?php echo esc_html( $seg->list_name ?? "List #{$seg->list_id}" ); ?></td>
									<td>
										<?php if ( empty( $condition_summaries ) ) : ?>
											<span style="color:#9ca3af;font-size:12px">No conditions (all active)</span>
										<?php else : ?>
											<?php echo implode( '<br>', $condition_summaries ); ?>
										<?php endif; ?>
									</td>
									<td>
										<button type="button" class="button-link aiem-danger aiem-seg-delete" data-id="<?php echo (int) $seg->id; ?>">Delete</button>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<?php endif; ?>
					</div>
				</div>
			</div>

			<script>
			var aiemSegLists = <?php echo wp_json_encode( array_map( fn($l) => ['id' => (int)$l->id, 'name' => $l->name], $lists ) ); ?>;
			</script>
			<?php
		}
	}

	public function page_reports(): void {
		$campaigns   = AIEM_DB::get_campaigns();
		$campaign_id = (int) ( $_GET['campaign_id'] ?? 0 );
		$campaign    = $campaign_id ? AIEM_DB::get_campaign( $campaign_id ) : null;
		$stats       = $campaign_id ? AIEM_DB::get_campaign_stats( $campaign_id ) : null;
		$sends       = $campaign_id ? AIEM_DB::get_sends_for_campaign( $campaign_id ) : [];
		$click_links = $campaign_id ? AIEM_DB::get_click_breakdown( $campaign_id ) : [];
		$runs        = $campaign_id ? AIEM_DB::get_campaign_runs( $campaign_id ) : [];
		?>
		<div class="wrap aiem-wrap">
			<h1>Reports</h1>

			<form method="get" class="aiem-toolbar">
				<input type="hidden" name="page" value="aiem-reports" />
				<label for="aiem-report-campaign">Campaign</label>
				<select name="campaign_id" id="aiem-report-campaign" onchange="this.form.submit()">
					<option value="">— Select Campaign —</option>
					<?php foreach ( $campaigns as $c ) : ?>
						<option value="<?php echo (int) $c->id; ?>" <?php selected( $campaign_id, (int) $c->id ); ?>>
							<?php echo esc_html( $c->name ); ?> — <?php echo esc_html( $c->status ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</form>

			<?php if ( $campaign && $stats ) : ?>
			<div class="aiem-stats-grid">
				<?php
				$open_rate   = $stats->sent > 0 ? round( $stats->opened / $stats->sent * 100, 1 ) : 0;
				$click_rate  = $stats->sent > 0 ? round( $stats->clicked / $stats->sent * 100, 1 ) : 0;
				$unsub_count = $stats->unsubscribed ?? 0;
				$unsub_rate  = $stats->sent > 0 ? round( $unsub_count / $stats->sent * 100, 1 ) : 0;
				$stat_items = [
					'Total'       => $stats->total,
					'Sent'        => $stats->sent,
					'Failed'      => $stats->failed,
					'Bounced'     => $stats->bounced ?? 0,
					'Opens'       => $stats->opened,
					'Open Rate'   => $open_rate . '%',
					'Clicks'      => $stats->clicked,
					'Click Rate'  => $click_rate . '%',
					'Unsubs'      => $unsub_count,
					'Unsub Rate'  => $unsub_rate . '%',
				];
				foreach ( $stat_items as $label => $value ) : ?>
					<div class="aiem-stat-card">
						<div class="aiem-stat-value"><?php echo esc_html( $value ); ?></div>
						<div class="aiem-stat-label"><?php echo esc_html( $label ); ?></div>
					</div>
				<?php endforeach; ?>
			</div>

			<?php if ( $campaign->status === 'sent' ) :
				$non_opener_count = AIEM_DB::count_non_openers( $campaign_id );
				if ( $non_opener_count > 0 ) : ?>
			<div style="margin:16px 0;">
				<button id="aiem-resend-non-openers" class="button button-primary"
					data-campaign="<?php echo (int) $campaign_id; ?>">
					Resend to non-openers (<?php echo (int) $non_opener_count; ?>)
				</button>
			</div>
			<?php endif; endif; ?>

			<?php if ( ! empty( $runs ) ) : ?>
			<h3>Previous Sends</h3>
			<table class="wp-list-table widefat fixed striped aiem-table">
				<thead>
					<tr><th>Sent</th><th>Subject</th><th>Delivered</th><th>Failed</th><th>Bounced</th><th>Open Rate</th><th>Click Rate</th><th>Unsubs</th></tr>
				</thead>
				<tbody>
				<?php foreach ( $runs as $run ) :
					$run_sent = (int) $run->sent; ?>
					<tr>
						<td><?php echo $run->sent_at ? esc_html( date_i18n( 'M j, Y g:ia', strtotime( $run->sent_at ) ) ) : '—'; ?></td>
						<td><?php echo esc_html( $run->subject ); ?></td>
						<td><?php echo (int) $run->sent; ?></td>
						<td><?php echo (int) $run->failed; ?></td>
						<td><?php echo (int) $run->bounced; ?></td>
						<td><?php echo esc_html( $run_sent ? round( (int) $run->opened / $run_sent * 100, 1 ) . '%' : '—' ); ?></td>
						<td><?php echo esc_html( $run_sent ? round( (int) $run->clicked / $run_sent * 100, 1 ) . '%' : '—' ); ?></td>
						<td><?php echo (int) $run->unsubscribed; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>

			<?php if ( ! empty( $sends ) ) : ?>
			<h3>Individual Sends</h3>
			<table class="wp-list-table widefat fixed striped aiem-table">
				<thead>
					<tr><th>Email</th><th>Status</th><th>Sent</th><th>Opens</th><th>Clicked</th></tr>
				</thead>
				<tbody>
				<?php foreach ( $sends as $s ) : ?>
					<tr>
						<td><?php echo esc_html( $s->email ); ?></td>
						<td><span class="aiem-badge aiem-status-<?php echo esc_attr( $s->status ); ?>"><?php echo esc_html( $s->status ); ?></span></td>
						<td><?php echo $s->sent_at ? esc_html( date( 'M j g:ia', strtotime( $s->sent_at ) ) ) : '—'; ?></td>
						<td><?php echo (int) $s->open_count; ?></td>
						<td><?php echo $s->clicked_at ? '<span class="aiem-badge aiem-status-subscribed">Yes</span>' : '—'; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>

			<?php if ( ! empty( $click_links ) ) : ?>
			<h3>Link Clicks</h3>
			<table class="wp-list-table widefat fixed striped aiem-table">
				<thead>
					<tr><th>URL</th><th style="width:80px">Clicks</th></tr>
				</thead>
				<tbody>
				<?php foreach ( $click_links as $link ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( $link->url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $link->url ); ?></a></td>
						<td><?php echo (int) $link->clicks; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>

			<?php endif; ?>
		</div>
		<?php
	}

	public function page_settings(): void {
		?>
		<div class="wrap aiem-wrap">
			<h1>Settings</h1>
			<?php $this->show_notice(); ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'aiem_save_settings' ); ?>
				<input type="hidden" name="action" value="aiem_save_settings" />

				<h2 class="title">OpenAI</h2>
				<table class="form-table">
					<tr>
						<th>API Key</th>
						<td>
							<input type="password" name="aiem_openai_key" value="<?php echo esc_attr( get_option( 'aiem_openai_key', '' ) ); ?>" class="regular-text" autocomplete="off" />
							<p class="description">Your OpenAI API key. Stored securely in WP options.</p>
						</td>
					</tr>
					<tr>
						<th>Model</th>
						<td>
							<?php
							$aiem_models  = AIEM_OpenAI::models();
							$aiem_current = AIEM_OpenAI::model();
							$aiem_retired = ! isset( $aiem_models[ $aiem_current ] );
							if ( $aiem_retired ) {
								// Keep showing a saved model that is no longer offered rather than silently changing it.
								$aiem_models = [ $aiem_current => $aiem_current . ' — retired by OpenAI' ] + $aiem_models;
							}
							?>
							<select name="aiem_openai_model">
								<?php foreach ( $aiem_models as $m => $m_label ) : ?>
									<option value="<?php echo esc_attr( $m ); ?>" <?php selected( $aiem_current, $m ); ?>><?php echo esc_html( $m_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php if ( $aiem_retired ) :
								$aiem_repl = AIEM_OpenAI::replacement_for( $aiem_current ); ?>
								<p class="description"><strong>This model has been retired.</strong> <?php echo $aiem_repl ? esc_html( 'Requests fall back to ' . $aiem_repl . '. ' ) : ''; ?>Choose a current model above.</p>
							<?php elseif ( in_array( $aiem_current, [ 'gpt-4o', 'gpt-4o-mini' ], true ) ) : ?>
								<p class="description">OpenAI retires this model on January 14, 2027. After that, requests fall back to <?php echo esc_html( AIEM_OpenAI::replacement_for( $aiem_current ) ); ?>. Switching sooner lets you check the results yourself.</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th>Max Output Tokens</th>
						<td>
							<input type="number" name="aiem_max_tokens" value="<?php echo (int) get_option( 'aiem_max_tokens', 2500 ); ?>" min="500" max="8000" class="small-text" />
							<p class="description">Default: 2500. Limits the length of the written email. When generating from a template, this is raised to 4000 automatically if below that. Current models also "think" before writing; room for that is added automatically on top of this number.</p>
						</td>
					</tr>
					<tr>
						<th>System Prompt</th>
						<td>
							<textarea id="aiem-system-prompt" name="aiem_system_prompt" rows="5" class="large-text"><?php echo esc_textarea( get_option( 'aiem_system_prompt', AIEM_OpenAI::default_body_prompt() ) ); ?></textarea>
							<p class="description">Used when generating without a template. <button type="button" class="button button-small" id="aiem-reset-prompt" style="margin-left:8px;">Reset to Default</button></p>
						</td>
					</tr>
					<tr>
						<th>Template System Prompt</th>
						<td>
							<textarea id="aiem-template-system-prompt" name="aiem_template_system_prompt" rows="8" class="large-text"><?php echo esc_textarea( get_option( 'aiem_template_system_prompt', AIEM_OpenAI::default_template_prompt() ) ); ?></textarea>
							<p class="description">Used when generating with an Email Editor template selected. <button type="button" class="button button-small" id="aiem-reset-template-prompt" style="margin-left:8px;">Reset to Default</button></p>
						</td>
					</tr>
				</table>

				<h2 class="title">Sending Defaults</h2>
				<table class="form-table">
					<tr>
						<th>Default From Name</th>
						<td><input type="text" name="aiem_from_name" value="<?php echo esc_attr( get_option( 'aiem_from_name', get_bloginfo( 'name' ) ) ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th>Default From Email</th>
						<td><input type="email" name="aiem_from_email" value="<?php echo esc_attr( get_option( 'aiem_from_email', get_option( 'admin_email' ) ) ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th>Default List</th>
						<td>
							<select name="aiem_default_list">
								<option value="">— None —</option>
								<?php foreach ( AIEM_DB::get_lists() as $l ) : ?>
									<option value="<?php echo (int) $l->id; ?>" <?php selected( get_option( 'aiem_default_list', 0 ), (int) $l->id ); ?>><?php echo esc_html( $l->name ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				</table>

				<h2 class="title">Subscriptions</h2>
				<table class="form-table">
					<tr>
						<th>Double Opt-in</th>
						<td>
							<label>
								<input type="checkbox" name="aiem_double_optin" value="1" <?php checked( get_option( 'aiem_double_optin', '0' ), '1' ); ?> />
								Require email confirmation before subscriber is activated
							</label>
							<p class="description">When enabled, new subscribers receive a confirmation email and stay <em>unconfirmed</em> until they click the link. Workflows fire only after confirmation.</p>
						</td>
					</tr>
					<tr>
						<th>Bounce Threshold</th>
						<td>
							<input type="number" name="aiem_bounce_threshold" value="<?php echo (int) get_option( 'aiem_bounce_threshold', 3 ); ?>" min="1" max="20" class="small-text" />
							<p class="description">After this many failed sends to the same address, the subscriber is marked <em>bounced</em> and excluded from future campaigns.</p>
						</td>
					</tr>
					<tr>
						<th><label for="aiem-inactive-days">Mark inactive after</label></th>
						<td>
							<?php
							$inactive_days  = (int) get_option( 'aiem_inactive_days', 0 );
							$inactive_since = (string) get_option( 'aiem_inactive_since', '' );
							?>
							<input type="number" id="aiem-inactive-days" name="aiem_inactive_days" value="<?php echo $inactive_days; ?>" min="0" max="3650" class="small-text" /> days without an open or click
							<p class="description">0 = off. Subscribers with no open or click for this long are marked <em>inactive</em>: campaigns skip them, but they stay on the list. If one later opens or clicks an older email, or signs up again, they become subscribed again. New subscribers get the full period, and the count only starts when this is switched on, since earlier opens weren't all recorded. Checked once a day.</p>
							<?php if ( $inactive_days && $inactive_since ) : ?>
								<p class="description">On since <?php echo esc_html( mysql2date( 'M j, Y', $inactive_since ) ); ?>; nobody is marked inactive before <?php echo esc_html( wp_date( 'M j, Y', strtotime( get_gmt_from_date( $inactive_since ) ) + $inactive_days * DAY_IN_SECONDS ) ); ?>.</p>
							<?php endif; ?>
						</td>
					</tr>
				</table>

				<h2 class="title">Sending</h2>
				<?php
				$aiem_avg      = (float) get_option( 'aiem_avg_send_seconds', 0 );
				$aiem_list_max = AIEM_DB::largest_list_size();
				$aiem_hour_n   = AIEM_DB::count_sent_last_hour();
				$aiem_backoffs = [];
				foreach ( AIEM_DB::get_sending_campaigns() as $aiem_c ) {
					$aiem_b = AIEM_Sender::get_backoff( (int) $aiem_c->id );
					if ( $aiem_b && $aiem_b['until'] > time() ) {
						$aiem_backoffs[] = [ $aiem_c, $aiem_b ];
					}
				}
				?>
				<table class="form-table">
					<tr>
						<th>Batch size</th>
						<td>
							<input type="number" id="aiem-batch-size" name="aiem_batch_size" value="<?php echo (int) get_option( 'aiem_batch_size', 50 ); ?>" min="1" max="500" class="small-text" />
							<p class="description">Most emails sent per batch. A batch also stops after <?php echo (int) AIEM_Sender::batch_time_budget(); ?> seconds (your server's time limit), so on a slow mail server fewer may go out.</p>
						</td>
					</tr>
					<tr>
						<th>Delay between batches</th>
						<td>
							<input type="number" id="aiem-batch-delay" name="aiem_batch_delay" value="<?php echo (int) get_option( 'aiem_batch_delay', 5 ); ?>" min="1" max="3600" class="small-text" /> seconds
							<span id="aiem-batch-delay-human" class="aiem-muted"></span>
							<p class="description">Pause between batches, up to 3600 (1 hour). Example: 600 = every 10 minutes.</p>
						</td>
					</tr>
					<tr>
						<th>Max emails per hour</th>
						<td>
							<input type="number" id="aiem-hourly-limit" name="aiem_hourly_limit" value="<?php echo (int) get_option( 'aiem_hourly_limit', 0 ); ?>" min="0" max="100000" class="small-text" />
							<p class="description">0 = no limit. Counts campaign emails sent in the last 60 minutes; when the limit is reached, sending waits until there is room. Sent in the last hour: <strong><?php echo (int) $aiem_hour_n; ?></strong>.</p>
						</td>
					</tr>
					<tr>
						<th>Max emails per minute</th>
						<td>
							<input type="number" id="aiem-per-minute" name="aiem_per_minute" value="<?php echo (int) get_option( 'aiem_per_minute', 0 ); ?>" min="0" max="600" class="small-text" />
							<p class="description">0 = no limit. Spreads emails evenly (6 = one every 10 seconds) instead of sending each batch in a burst. Proton refuses bursts with "too much mail"; 6 is about the pace that worked before. With this set, a short delay between batches (e.g. 5 s) is enough.</p>
						</td>
					</tr>
					<tr>
						<th>Reuse SMTP connection</th>
						<td>
							<label>
								<input type="checkbox" name="aiem_smtp_keepalive" value="1" <?php checked( get_option( 'aiem_smtp_keepalive', '1' ), '1' ); ?> />
								Keep the mail server connection open for a whole batch
							</label>
							<p class="description">Logs in to your SMTP server once per 10 emails instead of once per email. Providers like Proton refuse frequent logins ("Could not authenticate"). Turn off only if batches start failing after the first email.</p>
						</td>
					</tr>
					<tr>
						<th>Estimated pace</th>
						<td>
							<div id="aiem-pace" class="aiem-pace"
								data-avg="<?php echo esc_attr( $aiem_avg ); ?>"
								data-budget="<?php echo (int) AIEM_Sender::batch_time_budget(); ?>"
								data-list="<?php echo (int) $aiem_list_max; ?>"></div>
							<p class="description">Based on <?php echo $aiem_avg > 0 ? esc_html( sprintf( 'your mail server averaging %.1f s per email', $aiem_avg ) ) : 'an assumed 1.5 s per email (no campaign sent yet)'; ?>. With one login per batch, emails usually go out faster than this until the average updates.</p>
						</td>
					</tr>
					<tr>
						<th>If the mail server refuses</th>
						<td>
							<p class="description" style="margin-top:0">Rate-limit, quota, "try again later", connection and login errors don't mark subscribers failed. The email goes back in the queue and the campaign waits 15 minutes, doubling up to 4 hours between tries, until the server accepts mail again. Three non-bounce failures in a row are treated the same way.</p>
							<?php foreach ( $aiem_backoffs as [ $aiem_c, $aiem_b ] ) : ?>
								<div class="notice notice-warning inline" style="margin:8px 0 0">
									<p><strong><?php echo esc_html( $aiem_c->name ); ?></strong> is waiting until <?php echo esc_html( wp_date( get_option( 'time_format' ), (int) $aiem_b['until'] ) ); ?>. Server said: <code><?php echo esc_html( $aiem_b['error'] ); ?></code></p>
								</div>
							<?php endforeach; ?>
						</td>
					</tr>
				</table>

				<h2 class="title">WooCommerce</h2>
				<table class="form-table">
					<tr>
						<th>Products to include</th>
						<td>
							<input type="number" name="aiem_product_count" value="<?php echo (int) get_option( 'aiem_product_count', 5 ); ?>" min="1" max="20" class="small-text" />
							<p class="description">Number of recent WooCommerce products to pull into AI prompts.</p>
						</td>
					</tr>
					<tr>
						<th>Upcoming events only</th>
						<td>
							<label>
								<input type="checkbox" name="aiem_upcoming_only" value="1" <?php checked( get_option( 'aiem_upcoming_only', '1' ), '1' ); ?> />
								Only use products with an event date of today or later
							</label>
							<p class="description">The date is read from the product title or description (e.g. 11.20.2026 or 11.20.26). Products without a readable date are left out, so an old show is never promoted. If a recurring campaign finds no upcoming events, it sends nothing that week and emails you instead. Turn this off to also include products without a date.</p>
						</td>
					</tr>
					<tr>
						<th><label for="aiem-event-window">Only events in the next</label></th>
						<td>
							<input type="number" id="aiem-event-window" name="aiem_event_window_days" value="<?php echo (int) get_option( 'aiem_event_window_days', 0 ); ?>" min="0" max="365" class="small-text" /> days
							<p class="description">0 = no limit. Events dated later are left for a later email, so next weekend's shows don't fill this week's. Counts from the day the email is generated: a Thursday send with 3 covers Thursday to Sunday. If nothing falls in the window, a recurring campaign sends nothing and emails you, as above.</p>
						</td>
					</tr>
					<?php if ( function_exists( 'wc_get_products' ) ) :
						$woo_cats     = AIEM_WooCommerce::get_product_categories();
						$woo_tags     = AIEM_WooCommerce::get_product_tags();
						$saved_cats   = json_decode( get_option( 'aiem_woo_categories', '[]' ), true ) ?: [];
						$saved_tags   = json_decode( get_option( 'aiem_woo_tags', '[]' ), true ) ?: [];
					?>
					<tr>
						<th>Default categories</th>
						<td>
							<?php if ( $woo_cats ) : ?>
							<select name="aiem_woo_categories[]" multiple size="5" style="min-width:220px">
								<?php foreach ( $woo_cats as $term ) : ?>
									<option value="<?php echo (int) $term->term_id; ?>" <?php echo in_array( (int) $term->term_id, array_map( 'intval', $saved_cats ), true ) ? 'selected' : ''; ?>>
										<?php echo esc_html( $term->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">Hold Ctrl/Cmd to select multiple. Leave all unselected to include all categories.</p>
							<?php else : ?>
							<p class="description">No product categories found.</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th>Default tags</th>
						<td>
							<?php if ( $woo_tags ) : ?>
							<select name="aiem_woo_tags[]" multiple size="5" style="min-width:220px">
								<?php foreach ( $woo_tags as $term ) : ?>
									<option value="<?php echo (int) $term->term_id; ?>" <?php echo in_array( (int) $term->term_id, array_map( 'intval', $saved_tags ), true ) ? 'selected' : ''; ?>>
										<?php echo esc_html( $term->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">Hold Ctrl/Cmd to select multiple. Leave all unselected to include all tags.</p>
							<?php else : ?>
							<p class="description">No product tags found.</p>
							<?php endif; ?>
						</td>
					</tr>
					<?php endif; ?>
				</table>

				<h2 class="title">Data</h2>
				<table class="form-table">
					<tr>
						<th>Keep logs for</th>
						<td>
							<input type="number" name="aiem_log_retention_days" value="<?php echo (int) get_option( 'aiem_log_retention_days', 90 ); ?>" min="0" max="3650" class="small-text" /> days
							<p class="description">Older log entries and finished workflow queue items are deleted once a day. Enter 0 to keep everything.</p>
						</td>
					</tr>
					<tr>
						<th>On uninstall</th>
						<td>
							<label><input type="checkbox" name="aiem_delete_on_uninstall" value="1" <?php checked( get_option( 'aiem_delete_on_uninstall', '0' ), '1' ); ?> /> Delete all data when the plugin is deleted</label>
							<p class="description">Removes every subscriber, list, campaign, template, log and setting. Leave unticked to keep your data if the plugin is removed. Deactivating never deletes data.</p>
						</td>
					</tr>
				</table>

				<p class="submit"><button type="submit" class="button button-primary">Save Settings</button></p>
			</form>

			<h2 class="title">Maintenance</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Delete all log entries older than the specified number of days?');">
				<?php wp_nonce_field( 'aiem_purge_logs' ); ?>
				<input type="hidden" name="action" value="aiem_purge_logs" />
				<table class="form-table">
					<tr>
						<th>Purge old logs</th>
						<td>
							<input type="number" name="aiem_purge_days" value="30" min="1" max="3650" class="small-text" /> days
							<button type="submit" class="button button-secondary" style="margin-left:8px;">Purge Now</button>
							<p class="description">Delete log entries older than this many days right now. Logs are also trimmed automatically each day (see Data above).</p>
						</td>
					</tr>
				</table>
			</form>
		</div>
		<?php
	}

	// ── POST handlers ──────────────────────────────────────────────────────

	public function handle_save_list(): void {
		check_admin_referer( 'aiem_save_list' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}

		$name = sanitize_text_field( wp_unslash( $_POST['list_name'] ?? '' ) );
		$desc = sanitize_textarea_field( wp_unslash( $_POST['list_description'] ?? '' ) );

		if ( $name ) {
			AIEM_DB::create_list( $name, $desc );
			$this->redirect_with_notice( admin_url( 'admin.php?page=aiem-audience' ), 'List created.' );
		} else {
			$this->redirect_with_notice( admin_url( 'admin.php?page=aiem-audience' ), 'Name is required.', 'error' );
		}
	}

	public function handle_delete_list(): void {
		$list_id = (int) ( $_GET['list_id'] ?? 0 );
		check_admin_referer( 'aiem_delete_list_' . $list_id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}

		AIEM_DB::delete_list( $list_id );
		$this->redirect_with_notice( admin_url( 'admin.php?page=aiem-audience' ), 'List deleted.' );
	}

	public function handle_add_subscriber(): void {
		check_admin_referer( 'aiem_add_subscriber' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}

		$list_id = (int) ( $_POST['list_id'] ?? 0 );
		$email   = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$back    = admin_url( 'admin.php?page=aiem-audience&list_id=' . $list_id );

		if ( ! is_email( $email ) ) {
			$this->redirect_with_notice( $back, 'Invalid email address.', 'error' );
		}

		$result = AIEM_DB::insert_subscriber( [
			'list_id'    => $list_id,
			'email'      => $email,
			'first_name' => sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) ),
			'last_name'  => sanitize_text_field( wp_unslash( $_POST['last_name'] ?? '' ) ),
			'source'     => 'manual',
		] );

		if ( $result ) {
			$this->redirect_with_notice( $back, 'Subscriber added.' );
		} else {
			$this->redirect_with_notice( $back, 'Email already on this list.', 'error' );
		}
	}

	public function handle_delete_campaign(): void {
		$campaign_id = (int) ( $_GET['campaign_id'] ?? 0 );
		check_admin_referer( 'aiem_delete_campaign_' . $campaign_id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}

		AIEM_DB::delete_campaign( $campaign_id );
		$this->redirect_with_notice( admin_url( 'admin.php?page=aiem-campaigns' ), 'Campaign deleted.' );
	}

	public function handle_duplicate_campaign(): void {
		$campaign_id = (int) ( $_GET['campaign_id'] ?? 0 );
		check_admin_referer( 'aiem_duplicate_campaign_' . $campaign_id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}

		$new_id = AIEM_DB::duplicate_campaign( $campaign_id );
		if ( $new_id ) {
			wp_safe_redirect( admin_url( 'admin.php?page=aiem-campaign-edit&campaign_id=' . $new_id ) );
		} else {
			$this->redirect_with_notice( admin_url( 'admin.php?page=aiem-campaigns' ), 'Could not duplicate campaign.' );
		}
		exit;
	}

	public function handle_export_subscribers(): void {
		check_admin_referer( 'aiem_export_subscribers' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}

		$list_id = (int) ( $_POST['list_id'] ?? 0 );
		$_GET['list_id'] = $list_id;

		( new AIEM_Ajax() )->export_subscribers();
	}

	public function handle_bulk_subscribers(): void {
		check_admin_referer( 'aiem_bulk_subscribers' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}

		$list_id = (int) ( $_POST['list_id'] ?? 0 );
		$bulk    = sanitize_text_field( wp_unslash( $_POST['bulk_action'] ?? '' ) );
		$ids     = array_map( 'intval', (array) ( $_POST['subscriber_ids'] ?? [] ) );
		// Back to the same search, sort and page.
		$view = [];
		foreach ( [ 's', 'orderby', 'order', 'paged' ] as $k ) {
			$v = sanitize_text_field( wp_unslash( $_POST[ 'view_' . $k ] ?? '' ) );
			if ( $v !== '' ) {
				$view[ $k ] = $v;
			}
		}
		$back = add_query_arg( array_merge( [ 'page' => 'aiem-audience', 'list_id' => $list_id ], $view ), admin_url( 'admin.php' ) );

		if ( empty( $ids ) ) {
			$this->redirect_with_notice( $back, 'No subscribers selected.', 'error' );
		}

		if ( $bulk === 'unsubscribe' ) {
			$count = AIEM_DB::bulk_unsubscribe_subscribers( $ids );
			$this->redirect_with_notice( $back, "Unsubscribed {$count} subscriber(s)." );
		} elseif ( $bulk === 'reactivate' ) {
			$count = AIEM_DB::reactivate_inactive( $ids );
			$this->redirect_with_notice( $back, "Reactivated {$count} inactive subscriber(s)." );
		} elseif ( $bulk === 'delete' ) {
			$count = AIEM_DB::bulk_delete_subscribers( $ids );
			$this->redirect_with_notice( $back, "Deleted {$count} subscriber(s)." );
		} else {
			$this->redirect_with_notice( $back, 'Unknown action.', 'error' );
		}
	}

	public function handle_purge_logs(): void {
		check_admin_referer( 'aiem_purge_logs' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}

		$days    = max( 1, (int) ( $_POST['aiem_purge_days'] ?? 30 ) );
		$deleted = AIEM_DB::purge_logs( $days );
		$this->redirect_with_notice( admin_url( 'admin.php?page=aiem-settings' ), "Deleted {$deleted} log entries older than {$days} days." );
	}

	public function handle_save_settings(): void {
		check_admin_referer( 'aiem_save_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}

		$woo_cats_raw = isset( $_POST['aiem_woo_categories'] ) && is_array( $_POST['aiem_woo_categories'] )
			? array_map( 'intval', $_POST['aiem_woo_categories'] )
			: [];
		$woo_tags_raw = isset( $_POST['aiem_woo_tags'] ) && is_array( $_POST['aiem_woo_tags'] )
			? array_map( 'intval', $_POST['aiem_woo_tags'] )
			: [];

		$options = [
			'aiem_openai_key'       => sanitize_text_field( wp_unslash( $_POST['aiem_openai_key'] ?? '' ) ),
			'aiem_openai_model'     => sanitize_text_field( wp_unslash( $_POST['aiem_openai_model'] ?? AIEM_OpenAI::DEFAULT_MODEL ) ),
			'aiem_max_tokens'              => max( 500, min( 8000, (int) ( $_POST['aiem_max_tokens'] ?? 2500 ) ) ),
			'aiem_system_prompt'           => AIEM_OpenAI::sanitize_prompt( (string) wp_unslash( $_POST['aiem_system_prompt'] ?? '' ) ),
			'aiem_template_system_prompt'  => AIEM_OpenAI::sanitize_prompt( (string) wp_unslash( $_POST['aiem_template_system_prompt'] ?? '' ) ),
			'aiem_from_name'        => sanitize_text_field( wp_unslash( $_POST['aiem_from_name'] ?? '' ) ),
			'aiem_from_email'       => sanitize_email( wp_unslash( $_POST['aiem_from_email'] ?? '' ) ),
			'aiem_default_list'     => (int) ( $_POST['aiem_default_list'] ?? 0 ),
			'aiem_product_count'    => max( 1, (int) ( $_POST['aiem_product_count'] ?? 5 ) ),
			'aiem_upcoming_only'    => isset( $_POST['aiem_upcoming_only'] ) ? '1' : '0',
			'aiem_event_window_days' => max( 0, min( 365, (int) ( $_POST['aiem_event_window_days'] ?? 0 ) ) ),
			'aiem_double_optin'     => isset( $_POST['aiem_double_optin'] ) ? '1' : '0',
			'aiem_bounce_threshold' => max( 1, (int) ( $_POST['aiem_bounce_threshold'] ?? 3 ) ),
			'aiem_inactive_days'    => max( 0, min( 3650, (int) ( $_POST['aiem_inactive_days'] ?? 0 ) ) ),
			'aiem_batch_size'       => max( 1, min( 500, (int) ( $_POST['aiem_batch_size'] ?? 50 ) ) ),
			'aiem_batch_delay'      => max( 1, min( 3600, (int) ( $_POST['aiem_batch_delay'] ?? 5 ) ) ),
			'aiem_hourly_limit'     => max( 0, min( 100000, (int) ( $_POST['aiem_hourly_limit'] ?? 0 ) ) ),
			'aiem_smtp_keepalive'   => isset( $_POST['aiem_smtp_keepalive'] ) ? '1' : '0',
			'aiem_per_minute'       => max( 0, min( 600, (int) ( $_POST['aiem_per_minute'] ?? 0 ) ) ),
			'aiem_log_retention_days'  => max( 0, min( 3650, (int) ( $_POST['aiem_log_retention_days'] ?? 90 ) ) ),
			'aiem_delete_on_uninstall' => isset( $_POST['aiem_delete_on_uninstall'] ) ? '1' : '0',
			'aiem_woo_categories'   => wp_json_encode( $woo_cats_raw ),
			'aiem_woo_tags'         => wp_json_encode( $woo_tags_raw ),
		];

		foreach ( $options as $key => $value ) {
			update_option( $key, $value );
		}
		// The inactivity count starts when the rule is switched on.
		if ( $options['aiem_inactive_days'] > 0 && ! get_option( 'aiem_inactive_since' ) ) {
			update_option( 'aiem_inactive_since', current_time( 'mysql' ) );
		} elseif ( $options['aiem_inactive_days'] === 0 ) {
			delete_option( 'aiem_inactive_since' );
		}

		$this->redirect_with_notice( admin_url( 'admin.php?page=aiem-settings' ), 'Settings saved.' );
	}

	// ── Helpers ────────────────────────────────────────────────────────────

	private function redirect_with_notice( string $url, string $message, string $type = 'success' ): void {
		set_transient( 'aiem_admin_notice', [ 'message' => $message, 'type' => $type ], 30 );
		wp_safe_redirect( $url );
		exit;
	}

	private function show_notice(): void {
		$notice = get_transient( 'aiem_admin_notice' );
		if ( $notice ) {
			delete_transient( 'aiem_admin_notice' );
			$class = $notice['type'] === 'error' ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}
	}

	private function event_badge( string $event_type ): string {
		$map = [
			'subscribe'        => [ 'subscribed',   'Subscribe' ],
			'unsubscribe'      => [ 'unsubscribed',  'Unsubscribe' ],
			'open'             => [ 'scheduled',     'Open' ],
			'click'            => [ 'sending',       'Click' ],
			'send'             => [ 'sent',          'Send' ],
			'send_failed'      => [ 'failed',        'Failed' ],
			'bounce'           => [ 'bounced',       'Bounce' ],
			'confirm'          => [ 'subscribed',    'Confirm' ],
			'workflow_queued'  => [ 'draft',         'WF Queued' ],
			'workflow_sent'    => [ 'sent',          'WF Sent' ],
			'workflow_failed'  => [ 'failed',        'WF Failed' ],
			'confirm_email'        => [ 'scheduled', 'Confirm Email' ],
			'confirm_email_failed' => [ 'failed',    'Confirm Email Failed' ],
			'campaign_sent'        => [ 'sending',   'Campaign Sent' ],
			'campaign_skipped'     => [ 'failed',    'Campaign Skipped' ],
			'cron_check'       => [ 'scheduled',     'Cron Check' ],
			'cron_batch'       => [ 'sending',       'Cron Batch' ],
		];
		[ $class, $label ] = $map[ $event_type ] ?? [ 'draft', $event_type ];
		return '<span class="aiem-badge aiem-status-' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	public function page_info(): void {
		?>
		<div class="wrap aiem-wrap">
			<h1>Info &amp; Setup Guide</h1>
			<p>Follow these steps to get AI Email Marketing running on a fresh install.</p>

			<div class="aiem-panel aiem-prose" style="max-width:860px">

				<h2>Step 1 — Configure Sending Defaults</h2>
				<p>Go to <strong>AI Email Marketing → Settings</strong> and fill in:</p>
				<ul style="list-style:disc;margin-left:1.5em">
					<li><strong>Default From Name</strong> — the sender name subscribers will see (e.g. your brand name).</li>
					<li><strong>Default From Email</strong> — must match a domain your host is authorised to send from; mismatches cause spam-folder delivery or rejection.</li>
				</ul>
				<p>WordPress sends mail via <code>wp_mail()</code>. For reliable delivery, install an SMTP plugin (e.g. WP Mail SMTP) and point it at a transactional mail service (SendGrid, Mailgun, Postmark, SES).</p>

				<h2>Step 2 — Add an OpenAI API Key (optional)</h2>
				<p>Under <strong>Settings → OpenAI</strong>, paste your API key. This unlocks AI-generated subject lines, preview text, and email body copy when you create or edit a campaign. Without a key the plugin still works — you just write copy manually.</p>
				<ul style="list-style:disc;margin-left:1.5em">
					<li>Get a key at <strong>platform.openai.com → API keys</strong>.</li>
					<li>Default model is <code>gpt-6.1-sol</code>; switch to <code>gpt-6.1-terra</code> or <code>gpt-6-luna</code> for lower cost.</li>
				</ul>
				<p><strong>System Prompt vs. Campaign Prompt — what's the difference?</strong></p>
				<p>There are two separate inputs that shape what the AI writes:</p>
				<ul style="list-style:disc;margin-left:1.5em">
					<li><strong>System Prompt (Settings → OpenAI)</strong> — set once, applies to every generation. Think of it as the AI copywriter's standing job description: output format, tone rules, brand voice, and HTML structure requirements. The default instructs the AI to return inline-styled HTML with a headline, intro paragraph, product highlights, and a CTA button. Customise it to match your brand — e.g. add your company name, preferred tone (formal/casual), or colour guidelines.</li>
					<li><strong>AI Content Generator (Campaign edit page)</strong> — the per-campaign creative brief. Describe what <em>this specific email</em> should accomplish: what to promote, any offer or deadline, who the audience is, and the desired tone. Example: <em>"Promote our summer sale — 20% off all shoes. Create urgency around a 48-hour deadline. Friendly, energetic tone."</em> The AI uses your System Prompt as its instructions and your campaign prompt as the brief.</li>
				</ul>
				<p>A well-written System Prompt means you only need a short campaign prompt each time — the standing rules handle the rest.</p>

				<h2>Step 3 — Create a Subscriber List</h2>
				<p>Go to <strong>Audience → Lists</strong> and click <em>Add List</em>. Give it a name (e.g. "Newsletter"). Lists are containers for subscribers; you can have as many as you need and target them individually per campaign.</p>

				<h2>Step 4 — Add a Signup Form</h2>
				<p>Go to <strong>Forms</strong> and click <em>New Form</em>. Configure:</p>
				<ul style="list-style:disc;margin-left:1.5em">
					<li>Which list new subscribers are added to.</li>
					<li>Whether to show a GDPR consent checkbox.</li>
					<li>A custom success message.</li>
				</ul>
				<p>Once saved, copy the shortcode (e.g. <code>[aiem_form id="1"]</code>) and paste it into any page or widget area.</p>

				<h2>Step 5 — Enable Double Opt-in (recommended)</h2>
				<p>Under <strong>Settings → Subscriptions</strong>, tick <em>Double Opt-in</em>. New subscribers receive a confirmation email and stay <em>unconfirmed</em> until they click the link. Workflows and campaigns skip unconfirmed addresses, keeping your list clean and reducing spam complaints.</p>

				<h2>Step 6 — Create Your First Campaign</h2>
				<p>Go to <strong>Campaigns → New Campaign</strong>. Fill in the campaign name, then choose an audience (a list or a segment). From there:</p>
				<ul style="list-style:disc;margin-left:1.5em">
					<li><strong>With AI:</strong> type a brief in the <em>AI Content Generator</em> box and click <em>Generate with AI</em>. The subject line, preview text, and email body will all be filled in automatically. Review and edit before sending. <strong>Tip:</strong> select a template from the <em>Load from Email Editor</em> dropdown first — the AI will fill that template's layout with your content instead of generating free-form HTML, keeping your brand design intact.</li>
					<li><strong>Manually:</strong> type your subject line, preview text, and paste or write HTML directly in the email content area. Use the <em>Email Editor</em> to build a reusable template and load it here.</li>
				</ul>
				<p>When ready, click <em>Send Now</em>, or set a date/time and click <em>Schedule</em>. For recurring campaigns (daily/weekly/monthly), each send cycle will regenerate the subject, preview text, and body from your prompt automatically — so the content stays fresh without any manual work.</p>
				<p>The plugin batches sends in the background — see <strong>Settings → Sending</strong> to tune batch size and delay if your host throttles outbound mail.</p>

				<h2>Step 7 — Set Up Workflows (optional)</h2>
				<p>Workflows let you trigger emails automatically. Go to <strong>Workflows → New Workflow</strong> and choose a trigger:</p>
				<ul style="list-style:disc;margin-left:1.5em">
					<li><strong>New subscriber</strong> — welcome email fires when someone confirms opt-in (or subscribes, if double opt-in is off).</li>
					<li><strong>Post published</strong> — sends a notification email each time you publish a new post.</li>
					<li><strong>WooCommerce purchase</strong> — fires after a completed order (requires WooCommerce).</li>
				</ul>

				<h2>Step 8 — Monitor Delivery</h2>
				<p>Check <strong>Logs</strong> for per-send results and bounce counts. Subscribers that exceed the bounce threshold (default: 3) are automatically suppressed. Use <strong>Reports</strong> for aggregate stats.</p>

				<hr style="margin:2em 0">
				<p><strong>Need to customise email templates?</strong> Go to <strong>Email Editor</strong> to build reusable block-based templates, then load them into any campaign.</p>

			</div>
		</div>
		<?php
	}

	/** Pager: « ‹ [page] of N › », with a jump-to-page box. */
	private function pagination( int $total, int $per_page, int $current, array $query_args ): void {
		$pages = (int) ceil( $total / $per_page );
		if ( $pages <= 1 ) {
			return;
		}
		$current = min( $pages, max( 1, $current ) );
		$url     = function ( int $n ) use ( $query_args ): string {
			return esc_url( add_query_arg( array_merge( $query_args, [ 'paged' => $n ] ), admin_url( 'admin.php' ) ) );
		};
		$arrow = function ( int $n, string $glyph, string $label, bool $enabled ) use ( $url ): string {
			return $enabled
				? '<a class="aiem-pager-btn" href="' . $url( $n ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">' . $glyph . '</a>'
				: '<span class="aiem-pager-btn is-disabled" aria-hidden="true">' . $glyph . '</span>';
		};
		$from = ( $current - 1 ) * $per_page + 1;
		$to   = min( $total, $current * $per_page );
		?>
		<div class="tablenav"><div class="aiem-pager">
			<span class="aiem-pager-count"><?php echo esc_html( number_format( $from ) . '–' . number_format( $to ) . ' of ' . number_format( $total ) ); ?></span>
			<?php echo $arrow( 1, '&laquo;', 'First page', $current > 1 ); ?>
			<?php echo $arrow( $current - 1, '&lsaquo;', 'Previous page', $current > 1 ); ?>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="aiem-pager-jump">
				<?php foreach ( $query_args as $k => $v ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>" />
				<?php endforeach; ?>
				<label for="aiem-pager-input" class="screen-reader-text">Current page</label>
				<input type="number" id="aiem-pager-input" name="paged" value="<?php echo (int) $current; ?>" min="1" max="<?php echo (int) $pages; ?>" />
				<span>of <?php echo number_format( $pages ); ?></span>
			</form>
			<?php echo $arrow( $current + 1, '&rsaquo;', 'Next page', $current < $pages ); ?>
			<?php echo $arrow( $pages, '&raquo;', 'Last page', $current < $pages ); ?>
		</div></div>
		<?php
	}
}
