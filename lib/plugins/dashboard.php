<?php
// Included by plugin_settings.php after the instance administrator check.
use USLIMS\Plugin\Host\Diagnostics;
use USLIMS\Plugin\Host\License;

if ( !isset( $registry, $csrf, $badge ) )
  exit();

$ls = $registry->licenseState();
$plugins = $registry->plugins();
$reports = array();
$installed = $available = $ready = 0;
foreach ( $plugins as $p )
{
  $reports[$p->id] = Diagnostics::report( $registry, $p );
  $installed += (int) $p->installed;
  $available += (int) $p->available();
  $ready += (int) ( $reports[$p->id]['label'] === 'Ready' );
}
$licenseText = $ls['status'] === License::VALID ? 'Active' : ( $ls['status'] === 'none' ? 'Missing' : 'Inactive' );
$colors = array( 'Ready' => 'ok', 'Warning' => 'warn', 'Stale' => 'warn', 'Not ready' => 'bad' );
$results = array( 'ok' => 'Pass', 'warning' => 'Warning', 'error' => 'Failed' );
?>
<section class="plugin-dashboard">
  <dl class="plugin-summary">
    <div><dt>Installed</dt><dd><?= $installed ?> <small>of <?= count( $plugins ) ?></small></dd></div>
    <div><dt>Available to launch</dt><dd><?= $available ?></dd></div>
    <div><dt>Plugins ready</dt><dd><?= $ready ?></dd></div>
    <div><dt>License</dt><dd><a href="#license"><?= $licenseText ?></a></dd></div>
  </dl>
  <h2>Plugin status</h2>
  <?php if ( !$plugins ): ?>
    <p>No plugin packages are recorded for this instance. Install one from the list below, or with the deployment tool.</p>
  <?php else: ?>
    <p>Expand a plugin for installation details and health checks. Results older than five minutes are marked stale.</p>
    <div class="plugin-columns" aria-hidden="true"><span>Plugin / version</span><span>Availability</span><span>Readiness</span></div>
    <?php foreach ( $plugins as $p ):
      $report = $reports[$p->id];
      $label = $p->manifest->menu['label'] ?? $p->id;
      $status = !$p->installed ? $badge( 'bad', 'Install error' )
              : ( !$p->enabled ? $badge( 'off', 'Disabled' )
              : ( !$p->entitled ? $badge( 'warn', 'Unlicensed' ) : $badge( 'info', 'Available' ) ) );
      $open = ( $_GET['details'] ?? '' ) === $p->id;
    ?>
      <details class="plugin-row plugin-row-<?= !$p->installed ? 'bad' : ( $colors[$report['label']] ?? 'off' ) ?>" id="plugin-<?= $h( $p->id ) ?>"<?= $open ? ' open' : '' ?>>
        <summary>
          <span class="plugin-name"><?= $h( $label ) ?> <small><?= $h( $p->version ) ?></small></span>
          <span><?= $status ?></span>
          <span><?= $badge( $colors[$report['label']] ?? 'off', $report['label'] ) ?></span>
        </summary>
        <div class="plugin-info">
          <dl>
            <dt>Package</dt><dd><?= $h( $p->id ) ?> · <?= $p->installed ? 'Installed' : $h( $p->reason ) ?></dd>
            <dt>Access</dt><dd><?= $p->enabled ? 'Enabled' : 'Disabled' ?> · <?= $p->entitled ? 'Licensed' : 'No active license coverage' ?></dd>
          </dl>
          <?php if ( $report['checks'] ): ?>
            <strong>Last check · <?= gmdate( 'Y-m-d H:i:s', $report['time'] ) ?> UTC</strong>
            <ul>
              <?php foreach ( $report['checks'] as $check ): ?>
                <li><?= $badge( $check['status'] === 'error' ? 'bad' : ( $check['status'] === 'warning' ? 'warn' : 'ok' ), $results[$check['status']] ) ?>
                  <b><?= $h( $check['label'] ) ?></b> <?= $h( $check['message'] ) ?></li>
              <?php endforeach; ?>
            </ul>
          <?php elseif ( $p->available() && !$p->manifest->health ): ?>
            <p>This version does not provide health checks.</p>
          <?php endif; ?>
          <form method="post">
            <?= $csrf ?>
            <input type="hidden" name="plugin_id" value="<?= $h( $p->id ) ?>" />
            <?php if ( $p->available() && $p->manifest->health ): ?>
              <button type="submit" name="diagnose" value="<?= $h( $p->id ) ?>">Run diagnostics</button>
            <?php endif; ?>
            <?php
              // Level 0 gets the link where the package's defaults admit it. Core still checks the request.
              $permission = $p->available() && $p->manifest->settings ? $p->manifest->actionPermissions[$p->manifest->settings] ?? null : null;
              if ( $p->available() && $p->manifest->settings && ( (int) $_SESSION['userlevel'] > 0 ||
                   ( $permission && in_array( 0, $p->manifest->permissions[$permission]['levels'], true ) ) ) ): ?>
              <a href="plugin.php?plugin=<?= $h( $p->id ) ?>&amp;action=<?= $h( $p->manifest->settings ) ?>">Settings</a>
            <?php endif; ?>
            <?php if ( $p->installed || $p->enabled ): ?>
              <button type="submit" name="enable" value="<?= $p->enabled ? '0' : '1' ?>"><?= $p->enabled ? 'Disable' : 'Enable' ?></button>
            <?php endif; ?>
          </form>
        </div>
      </details>
    <?php endforeach; ?>
  <?php endif; ?>
</section>
<?php if ( $staged = $registry->stagedPackages() ): ?>
<section class="plugin-staged">
  <h2>Install a plugin</h2>
  <p>These packages are on the server but not installed here. Run a package's database updates first. A new plugin stays off until you enable it.</p>
  <ul>
    <?php foreach ( $staged as $id => $versions ): foreach ( $versions as $version => $package ): ?>
      <li>
        <b><?= $h( $package['manifest']->menu['label'] ?? $id ) ?></b> <small><?= $h( "$id $version" ) ?></small>
        <?php if ( $package['manifest'] ): ?>
          <form method="post">
            <?= $csrf ?>
            <input type="hidden" name="package" value="<?= $h( $id ) ?>" />
            <input type="hidden" name="version" value="<?= $h( $version ) ?>" />
            <button type="submit" name="install" value="1" aria-label="Install <?= $h( "$id $version" ) ?>">Install</button>
          </form>
        <?php else: ?>
          <span>Cannot be installed: <?= $h( $package['reason'] ) ?></span>
        <?php endif; ?>
      </li>
    <?php endforeach; endforeach; ?>
  </ul>
</section>
<?php endif; ?>
