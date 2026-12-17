<?php if ( ! defined( 'ABSPATH' ) ) {
	die( 'Kangaroos cannot fly!' ); } ?>

<?php $data = Ai1wm_Debug_Database::get_data(); ?>

<h2>Database Overview</h2>
<table class="widefat striped ai1wm-debug-table">
	<thead>
		<tr>
			<th>Setting</th>
			<th>Value</th>
		</tr>
	</thead>
	<tbody>
		<tr>
			<td>Database Version</td>
			<td><?php echo esc_html( $data['version'] ); ?></td>
		</tr>
		<tr>
			<td>Database Name</td>
			<td><?php echo esc_html( $data['name'] ); ?></td>
		</tr>
		<tr>
			<td>Database Host</td>
			<td><?php echo esc_html( $data['host'] ); ?></td>
		</tr>
		<tr>
			<td>Charset</td>
			<td><?php echo esc_html( $data['charset'] ); ?></td>
		</tr>
		<tr>
			<td>Collation</td>
			<td><?php echo esc_html( $data['collate'] ); ?></td>
		</tr>
		<tr>
			<td>Table Prefix</td>
			<td><?php echo esc_html( $data['prefix'] ); ?></td>
		</tr>
		<tr>
			<td>Total Database Size</td>
			<td><?php echo esc_html( $data['total_size'] ); ?></td>
		</tr>
		<tr>
			<td>Autoloaded Options Size</td>
			<td><?php echo esc_html( $data['autoloaded_size'] ); ?></td>
		</tr>
	</tbody>
</table>

<?php if ( Ai1wm_Debug_Database::can_check() ) : ?>
<section id="ai1wm-debug-database-check" aria-labelledby="ai1wm-debug-check-title">
	<h2 id="ai1wm-debug-check-title">Database Check</h2>
	<div class="ai1wm-debug-check-body">
		<?php if ( Ai1wm_Debug_Database::supports_check() ) : ?>
			<p class="description">Test SQL writes in temporary files without changing your data. Fast check splits failed groups to find individual rows. Row by row uses the original exporter.</p>
			<div class="ai1wm-debug-check-controls">
				<select id="ai1wm-debug-check-mode" aria-label="Check mode">
					<option value="batch" selected>Fast check</option>
					<option value="exact">Row by row</option>
				</select>
				<button type="button" id="ai1wm-debug-check-run" class="button button-primary">Check database</button>
				<button type="button" id="ai1wm-debug-check-stop" class="button" hidden>Cancel check</button>
				<span id="ai1wm-debug-check-stage" role="status" aria-live="polite">Ready to check all export tables</span>
			</div>
			<progress id="ai1wm-debug-check-progress" aria-label="Tables checked" hidden></progress>
			<div id="ai1wm-debug-check-summary" hidden>
				<div><strong id="ai1wm-debug-check-tables">0</strong>Tables checked</div>
				<div><strong id="ai1wm-debug-check-count">0</strong>Rows checked</div>
				<div><strong id="ai1wm-debug-check-hits">0</strong>Repeated failures</div>
				<div><strong id="ai1wm-debug-check-other">0</strong>Other failures</div>
				<div id="ai1wm-debug-check-work" hidden></div>
			</div>
			<div id="ai1wm-debug-check-details" hidden>
				<h3>Rows with write errors</h3>
				<div class="ai1wm-debug-check-scroll">
					<table aria-label="Rows with write errors" class="widefat striped ai1wm-debug-table">
						<thead>
							<tr>
								<th><input type="checkbox" id="ai1wm-debug-check-all" aria-label="Select all available rows" /></th>
								<th>Table</th>
								<th>Row key</th>
								<th>Position</th>
								<th>Write result</th>
							</tr>
						</thead>
						<tbody id="ai1wm-debug-check-rows"></tbody>
					</table>
				</div>
				<div class="ai1wm-debug-check-controls">
					<button type="button" id="ai1wm-debug-check-save" class="button button-primary" disabled>Download SQL</button>
					<button type="button" id="ai1wm-debug-check-delete" class="button ai1wm-debug-button-danger" disabled>Delete selected…</button>
					<span id="ai1wm-debug-check-selection">0 selected</span>
				</div>
				<p class="description">SQL contains original row values and may include private information. Store it securely. Only confirmed, unchanged rows can be removed.</p>
			</div>
			<div id="ai1wm-debug-check-confirm" hidden>
				<h3>Delete these rows from the live database?</h3>
				<ul id="ai1wm-debug-check-review"></ul>
				<p>This permanently deletes the listed rows. Other data may refer to them. Download SQL first if you want a copy.</p>
				<label for="ai1wm-debug-check-phrase">Type <strong id="ai1wm-debug-check-required"></strong> to confirm</label>
				<div class="ai1wm-debug-check-controls">
					<input type="text" id="ai1wm-debug-check-phrase" autocomplete="off" spellcheck="false" />
					<button type="button" id="ai1wm-debug-check-apply" class="button ai1wm-debug-button-danger" disabled>Delete permanently</button>
					<button type="button" id="ai1wm-debug-check-cancel" class="button">Cancel</button>
				</div>
			</div>
			<div id="ai1wm-debug-check-notice" class="notice notice-info inline" role="status" aria-live="polite" hidden><p></p></div>
			<button class="button" id="ai1wm-debug-check-extra" type="button" hidden>Include additional tables</button>
		<?php else : ?>
			<p>This check requires WordPress 6.5 or later and the standard MySQL or MariaDB exporter in All-in-One WP Migration 7.114 or a compatible development build.</p>
		<?php endif; ?>
	</div>
</section>
<?php endif; ?>

<h2>Database Tables (<?php echo esc_html( $data['prefix'] ); ?>*)</h2>
<p>
	<button type="button" class="button" id="ai1wm-debug-load-tables">Load Tables</button>
	<span id="ai1wm-debug-tables-loading" style="display:none;">Loading...</span>
</p>
<table class="widefat striped ai1wm-debug-table" id="ai1wm-debug-tables-list" style="display:none;">
	<thead>
		<tr>
			<th>Table Name</th>
			<th>Engine</th>
			<th>Rows</th>
			<th>Data Size</th>
			<th>Index Size</th>
			<th>Total Size</th>
		</tr>
	</thead>
	<tbody>
	</tbody>
</table>

<div id="ai1wm-debug-non-prefixed-wrapper" style="display:none; margin-top: 2em;">
	<h2>Non-Prefixed Tables</h2>
	<p class="description">Tables that do not use the WordPress prefix <code><?php echo esc_html( $data['prefix'] ); ?></code>. These may belong to other applications or old WordPress installations.</p>
	<table class="widefat striped ai1wm-debug-table" id="ai1wm-debug-non-prefixed-list">
		<thead>
			<tr>
				<th>Table Name</th>
				<th>Engine</th>
				<th>Rows</th>
				<th>Data Size</th>
				<th>Index Size</th>
				<th>Total Size</th>
			</tr>
		</thead>
		<tbody>
		</tbody>
	</table>
</div>
