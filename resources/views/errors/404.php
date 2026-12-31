<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>404 · <?= e(setting('company_name', 'AONExperts')) ?></title>
  <?php \App\Core\View::partial('partials/favicon'); ?>
  <style>
    body{font-family:"Cabin",Calibri,"Segoe UI",Arial,sans-serif;background:#f3f4f6;display:grid;place-items:center;min-height:100vh;margin:0;color:#211F23}
    .box{background:#fff;padding:40px;border-radius:20px;text-align:center;box-shadow:0 20px 40px rgba(0,0,0,.06)}
    h1{color:<?= e(brand_theme()['primary']) ?>;font-size:64px;margin:0}
    a{color:<?= e(brand_theme()['primary']) ?>;font-weight:700;text-decoration:none}
  </style>
</head>
<body>
  <div class="box">
    <h1>404</h1>
    <p>Page not found</p>
    <a href="<?= \App\Core\View::url('dashboard') ?>">Back to Dashboard</a>
  </div>
</body>
</html>
