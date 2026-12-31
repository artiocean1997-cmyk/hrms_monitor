<div class="page-head">
  <div>
    <h1>Employee Screenshot Monitoring</h1>
    <p>Authorized desktop screenshots captured during active attendance</p>
  </div>
  <div class="d-flex gap-2">
    <?php if (is_file(BASE_PATH . '/public/downloads/AONExperts-HRMS-Monitor-Setup.exe')): ?>
      <a href="<?= e(asset('downloads/AONExperts-HRMS-Monitor-Setup.exe')) ?>" class="btn btn-sm btn-brand" download>
        <i class="fa-solid fa-download me-1"></i> Download Monitor Setup
      </a>
    <?php endif; ?>
    <a href="<?= url('monitoring/activity-levels?date=' . urlencode($date)) ?>" class="btn btn-sm btn-outline-secondary">
      <i class="fa-solid fa-chart-line me-1"></i> Activity Levels
    </a>
  </div>
</div>

<?php if (is_file(BASE_PATH . '/public/downloads/AONExperts-HRMS-Monitor-Setup.exe')): ?>
<div class="panel mb-3">
  <div class="panel-body">
    <strong>Desktop Monitor app</strong>
    <p class="mb-2 text-muted">Download <code>AONExperts-HRMS-Monitor-Setup.exe</code> on that employee's own PC and run the installer. After install, open <b><?= e(setting('company_name', 'AONExperts')) ?></b> from the Desktop or Start Menu. The employee logs in and punches in inside this app. Chrome is not required. Keep the app open during work. Screenshots start after Punch In and are taken from the PC where the app is running. Device shows the Windows PC name, not the employee name.</p>
    <a href="<?= e(asset('downloads/AONExperts-HRMS-Monitor-Setup.exe')) ?>" class="btn btn-sm btn-outline-secondary" download>
      <i class="fa-solid fa-file-arrow-down me-1"></i> AONExperts-HRMS-Monitor-Setup.exe
    </a>
  </div>
</div>
<?php endif; ?>

<div class="panel mb-3">
  <div class="panel-body">
    <form method="get" action="<?= url('monitoring/screenshots') ?>" class="row g-2 align-items-end">
      <div class="col-md-4">
        <label class="form-label">Date</label>
        <input type="date" name="date" class="form-control" value="<?= e($date) ?>">
      </div>
      <div class="col-md-5">
        <label class="form-label">Employee</label>
        <select name="employee_id" class="form-select select2" data-placeholder="Search employee">
          <option value="0">All Employees</option>
          <?php foreach ($employees as $emp): ?>
            <option value="<?= (int) $emp['id'] ?>" <?= $empId === (int) $emp['id'] ? 'selected' : '' ?>>
              <?= e($emp['employee_code'] . ' - ' . $emp['first_name'] . ' ' . $emp['last_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <button class="btn btn-brand w-100"><i class="fa-solid fa-filter me-1"></i> Filter</button>
      </div>
    </form>
  </div>
</div>

<!-- Sessions Summary -->
<div class="panel mb-3">
  <div class="panel-header"><h3>Monitoring Sessions (<?= count($sessions) ?>)</h3></div>
  <div class="panel-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0">
        <thead>
          <tr>
            <th>Employee</th>
            <th>Device</th>
            <th>Punch In</th>
            <th>Punch Out</th>
            <th>Screenshots</th>
            <th>Status</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($sessions)): ?>
            <tr><td colspan="7" class="text-center text-muted py-4">No monitoring sessions found for <?= e($date) ?>.</td></tr>
          <?php else: foreach ($sessions as $s): ?>
            <tr>
              <td><strong><?= e($s['first_name'] . ' ' . $s['last_name']) ?></strong><br><small class="text-muted"><?= e($s['employee_code']) ?></small></td>
              <td>
                <?php if ($s['device_name']): ?>
                  <?= e($s['device_name']) ?><br><small class="text-muted"><?= e($s['platform'] . ' ' . $s['os_version']) ?></small>
                <?php else: ?>
                  <span class="text-muted">Not paired</span>
                <?php endif; ?>
              </td>
              <td><?= $s['punch_in'] ? e(date('h:i A', strtotime($s['punch_in']))) : '—' ?></td>
              <td><?= $s['punch_out'] ? e(date('h:i A', strtotime($s['punch_out']))) : '<span class="badge bg-success-subtle text-success">Working</span>' ?></td>
              <td><span class="badge bg-primary-subtle text-primary"><?= (int) $s['screenshots_count'] ?></span></td>
              <td>
                <?php
                  $badge = match ($s['status']) {
                    'active' => 'bg-success',
                    'paused' => 'bg-warning text-dark',
                    'revoked' => 'bg-danger',
                    default => 'bg-secondary',
                  };
                ?>
                <span class="badge <?= $badge ?>"><?= e(ucfirst($s['status'])) ?></span>
              </td>
              <td class="text-end">
                <?php if (!empty($s['device_id'])): ?>
                  <form method="post" action="<?= url('monitoring/devices/' . (int) $s['device_id'] . '/revoke') ?>" onsubmit="return confirm('Revoke this PC from the employee? Screenshots from this PC will stop.');">
                    <?= csrf_field() ?>
                    <button class="btn btn-sm btn-outline-danger">Revoke PC</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- Screenshot Thumbnail Gallery & Timeline -->
<div class="panel">
  <div class="panel-header"><h3>Screenshot Gallery (<?= count($screenshots) ?>)</h3></div>
  <div class="panel-body">
    <?php if (empty($screenshots)): ?>
      <p class="text-muted text-center py-4 mb-0">No screenshots captured for the selected filters.</p>
    <?php else: ?>
      <div class="row g-3">
        <?php foreach ($screenshots as $sc): ?>
          <?php $imgUrl = url('monitoring/screenshots/' . (int) $sc['id'] . '/view'); ?>
          <div class="col-sm-6 col-md-4 col-lg-3">
            <div class="card h-100 shadow-sm">
              <a href="javascript:void(0)" onclick="openShotModal('<?= e($imgUrl) ?>', '<?= e($sc['first_name'] . ' ' . $sc['last_name']) ?>', '<?= e(date('d M Y, h:i:s A', strtotime($sc['captured_at']))) ?>', '<?= e($sc['monitor_label'] ?? 'Monitor 1') ?>')">
                <img src="<?= e($imgUrl) ?>" loading="lazy" class="card-img-top" alt="Screenshot" style="height:160px;object-fit:cover;background:#111;">
              </a>
              <div class="card-body p-2">
                <div class="fw-semibold small"><?= e($sc['first_name'] . ' ' . $sc['last_name']) ?></div>
                <div class="text-muted small"><?= e(date('h:i:s A', strtotime($sc['captured_at']))) ?> · <?= e($sc['monitor_label'] ?? 'M1') ?></div>
                <?php if ($sc['activity_percent'] !== null): ?>
                  <div class="progress mt-1" style="height:5px;" title="Activity: <?= (int) $sc['activity_percent'] ?>%">
                    <div class="progress-bar bg-success" style="width:<?= (int) $sc['activity_percent'] ?>%"></div>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <?php if (($totalPages ?? 1) > 1): ?>
    <div class="panel-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
      <small class="text-muted">Page <?= (int) $currentPage ?> of <?= (int) $totalPages ?> (<?= (int) $totalShots ?> screenshots)</small>
      <nav>
        <ul class="pagination pagination-sm mb-0">
          <?php
            $baseQuery = http_build_query(array_filter(['date' => $date, 'employee_id' => $empId > 0 ? $empId : null, 'session_id' => $sessionId > 0 ? $sessionId : null]));
            $startP = max(1, $currentPage - 2);
            $endP = min($totalPages, $currentPage + 2);
          ?>
          <li class="page-item <?= $currentPage <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= url('monitoring/screenshots?' . $baseQuery . '&p=' . ($currentPage - 1)) ?>">&laquo;</a>
          </li>
          <?php for ($i = $startP; $i <= $endP; $i++): ?>
            <li class="page-item <?= $i === (int) $currentPage ? 'active' : '' ?>">
              <a class="page-link" href="<?= url('monitoring/screenshots?' . $baseQuery . '&p=' . $i) ?>"><?= $i ?></a>
            </li>
          <?php endfor; ?>
          <li class="page-item <?= $currentPage >= $totalPages ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= url('monitoring/screenshots?' . $baseQuery . '&p=' . ($currentPage + 1)) ?>">&raquo;</a>
          </li>
        </ul>
      </nav>
    </div>
  <?php endif; ?>
</div>

<!-- Full-size Preview Modal -->
<div class="modal fade" id="shotPreviewModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="shotModalTitle">Screenshot Preview</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body text-center bg-dark p-2">
        <img id="shotModalImg" src="" alt="Full Screenshot" class="img-fluid" style="max-height:80vh;">
      </div>
    </div>
  </div>
</div>

<script>
function openShotModal(url, emp, time, monitor) {
  document.getElementById('shotModalTitle').textContent = emp + ' · ' + time + ' (' + monitor + ')';
  document.getElementById('shotModalImg').src = url;
  new bootstrap.Modal(document.getElementById('shotPreviewModal')).show();
}
</script>
