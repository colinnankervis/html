<?php
declare(strict_types=1);

require __DIR__ . '/lib/app.php';

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Claimant</title>
  <?= theme_boot() ?>
  <link rel="stylesheet" href="/front.css">
</head>
<body class="splash-page">
  <?= theme_button() ?>
  <h1 class="sr-only">Claimant</h1>
  <div class="splash-column">
    <a class="splash" href="/enter.php">
      <img src="/claimant.jpg" width="1728" height="1152" alt="">
      <span class="sr-only">Enter</span>
    </a>
    <?= running_games_section() ?>
  </div>
  <?= page_scripts(false) ?>
</body>
</html>
