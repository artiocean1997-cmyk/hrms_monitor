<div class="page-head">
  <div>
    <h1>Activity Levels</h1>
    <p>Employee desktop activity levels &amp; monitoring session summary</p>
  </div>
  <a href="<?= url('monitoring/screenshots?date=' . urlencode($date)) ?>" class="btn btn-sm btn-brand">
    <i class="fa-solid fa-images me-1"></i> View Screenshots
  </a>
</div>

<div class="panel">
  <div class="panel-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div>
      <h5 class="mb-0">Activity Log History</h5>
      <small class="text-muted">System &amp; user activity history for Admin and all employees</small>
    </div>
  </div>
  <div class="panel-body border-bottom">
    <form method="get" action="<?= url('monitoring/activity-levels') ?>" class="row g-2 align-items-end">
      <input type="hidden" name="employee_id" value="<?= (int) $empId ?>">
      <div class="col-md-4">
        <label class="form-label">Date</label>
        <input type="date" name="date" class="form-control" value="<?= e($date) ?>">
      </div>
      <div class="col-md-5">
        <label class="form-label">Admin / Employee</label>
        <select name="user_id" class="form-select select2" data-placeholder="Search admin or employee">
          <option value="0">All (Admin &amp; Employees)</option>
          <?php foreach ($activityUsers as $u): ?>
            <?php
              $isEmp = !empty($u['employee_id']);
              $label = $isEmp
                ? trim(($u['employee_code'] ?? '') . ' - ' . ($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''))
                : 'Admin - ' . ($u['name'] ?: ($u['username'] ?: $u['email']));
            ?>
            <option value="<?= (int) $u['user_id'] ?>" <?= (int) $userId === (int) $u['user_id'] ? 'selected' : '' ?>>
              <?= e($label) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <button class="btn btn-brand w-100"><i class="fa-solid fa-filter me-1"></i> Filter Logs</button>
      </div>
    </form>
  </div>
</div>


<div class="panel mt-4">
  <div class="panel-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div>
      <h5 class="mb-0">App &amp; URL Activity Log</h5>
      <small class="text-muted">Productivity, active window/URL, and duration tracked by Desktop Monitor</small>
    </div>
  </div>
  <div class="panel-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0">
        <thead>
          <tr>
            <th class="text-center">Productivity</th>
            <th>Date</th>
            <th>Duration</th>
            <th>Title</th>
            <th>Description</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($appActivities)): ?>
            <tr><td colspan="5" class="text-center text-muted py-4">No app/URL activity recorded for <?= e($date) ?>.</td></tr>
          <?php else: foreach ($appActivities as $aa): ?>
            <?php
              $dur = (int) $aa['duration_seconds'];
              $durFormatted = sprintf('%02d:%02d:%02d', intdiv($dur, 3600), intdiv($dur % 3600, 60), $dur % 60);
              $dateFormatted = date('d-M-Y H:i:s', strtotime($aa['started_at'])) . ' IST';
            ?>
            <tr>
              <td class="text-center">
                <?php if ((int) $aa['is_productive'] === 1): ?>
                  <i class="fa-solid fa-circle-check text-success fs-5" title="Productive"></i>
                <?php else: ?>
                  <i class="fa-solid fa-circle-xmark text-danger fs-5" title="Unproductive"></i>
                <?php endif; ?>
              </td>
              <td><small><?= e($dateFormatted) ?></small></td>
              <td><code><?= e($durFormatted) ?></code></td>
              <td style="max-width:340px; word-break:break-word;"><?= e(trim(str_replace(['●', '•'], '', (string) $aa['title']))) ?></td>
              <td>
                <?php
                  $desc = (string) ($aa['description'] ?? ($aa['app_name'] ?? '—'));
                  $isLink = preg_match('/^(https?:\/\/)?([a-z0-9.-]+\.[a-z]{2,}|localhost)(:\d+)?(\/.*)?$/i', $desc);
                  if ($isLink) {
                      $href = preg_match('/^https?:\/\//i', $desc)
                          ? $desc
                          : ((stripos($desc, 'localhost') === 0 ? 'http://' : 'https://') . $desc);
                ?>
                  <a href="<?= e($href) ?>" target="_blank" rel="noopener noreferrer" class="text-primary text-decoration-none">
                    <?= e($desc) ?>
                  </a>
                <?php } else { ?>
                  <span class="text-muted"><?= e($desc) ?></span>
                <?php } ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php if (($totalPages ?? 1) > 1): ?>
    <div class="panel-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
      <small class="text-muted">Page <?= (int) $currentPage ?> of <?= (int) $totalPages ?> (<?= (int) $totalApps ?> records)</small>
      <nav>
        <ul class="pagination pagination-sm mb-0">
          <?php
            $baseQuery = http_build_query(array_filter(['date' => $date, 'user_id' => $userId > 0 ? $userId : null, 'employee_id' => $empId > 0 ? $empId : null]));
            $startP = max(1, $currentPage - 2);
            $endP = min($totalPages, $currentPage + 2);
          ?>
          <li class="page-item <?= $currentPage <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= url('monitoring/activity-levels?' . $baseQuery . '&p=' . ($currentPage - 1)) ?>">&laquo;</a>
          </li>
          <?php for ($i = $startP; $i <= $endP; $i++): ?>
            <li class="page-item <?= $i === (int) $currentPage ? 'active' : '' ?>">
              <a class="page-link" href="<?= url('monitoring/activity-levels?' . $baseQuery . '&p=' . $i) ?>"><?= $i ?></a>
            </li>
          <?php endfor; ?>
          <li class="page-item <?= $currentPage >= $totalPages ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= url('monitoring/activity-levels?' . $baseQuery . '&p=' . ($currentPage + 1)) ?>">&raquo;</a>
          </li>
        </ul>
      </nav>
    </div>
  <?php endif; ?>
</div>
