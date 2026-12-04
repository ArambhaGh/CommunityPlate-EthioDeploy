<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/helpers.php';

$topDonors = [];
$pageError = '';
try {
    $conn = getDbConnection();
    $topDonors = getTopDonors($conn, 10)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Leaderboard load failed: ' . $e->getMessage());
    $pageError = 'The leaderboard is temporarily unavailable. Please try again shortly.';
}
function leaderboard_escape($value) {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function leaderboard_meals($value) {
    if ((float)$value <= 0) return '—';
    return rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.') . ' meals';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#123c32">
<title>Community impact — Community Plate</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:ital,wght@0,600;0,700;1,600&display=swap" rel="stylesheet">
<style>
:root{font-family:'DM Sans',sans-serif;color:#1b3029;background:#fbfaf6;font-synthesis:none;text-rendering:optimizeLegibility;--green:#153f34;--deep:#10372e;--lime:#d7ef86;--cream:#f6f4ec;--muted:#77837b;--line:#e7e8df}
*{box-sizing:border-box}body{margin:0;background:#fbfaf6}a{color:inherit;text-decoration:none}
.topbar{height:78px;display:flex;align-items:center;justify-content:space-between;padding:0 7.2%;background:#fbfaf6;border-bottom:1px solid #ecece5;position:relative;z-index:2}
.brand{display:flex;align-items:center;gap:10px;font-weight:700;font-size:19px;letter-spacing:-.8px;color:#173e34}.brand-mark{width:34px;height:34px;border-radius:11px;background:#d9ed9a;display:grid;place-items:center;color:#214c3d;font-size:20px}.brand-light{font-weight:400;color:#688176}
.nav{display:flex;gap:34px;margin-left:40px}.nav a{font-size:13px;color:#64736b;font-weight:600}.nav a:hover,.nav a.active{color:#183e33}
.top-actions{display:flex;align-items:center;gap:10px}.btn{border:0;border-radius:8px;padding:11px 16px;display:inline-flex;align-items:center;justify-content:center;gap:9px;font-size:12px;font-weight:700}.btn-dark{background:var(--green);color:#fff}.btn-quiet{background:transparent;color:#234638}
.content-page{max-width:1120px;margin:0 auto;padding:76px 28px 100px;min-height:620px}
.page-intro{text-align:center;max-width:700px;margin:0 auto 42px}.section-kicker{font-size:10px;font-weight:700;letter-spacing:2px;color:#718a7b}.page-intro h1{font-size:clamp(42px,5vw,62px);line-height:1.02;letter-spacing:-2.5px;margin:15px 0;color:#1b3029}.page-intro h1 em{font-family:'Playfair Display',serif;font-weight:600;color:#6c9477}.page-intro p{font-size:15px;line-height:1.8;color:#77837b;margin:0 auto;max-width:580px}
.impact-card{background:#fff;border:1px solid #e9ebe3;border-radius:18px;box-shadow:0 14px 40px #1a35200b;overflow:hidden}
.table-head{padding:22px 28px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--line)}.table-head h2{font-size:17px;margin:0;color:#1b3029}.table-head span{font-size:12px;color:#77837b}
table{width:100%;border-collapse:collapse;text-align:left}th{font-size:11px;text-transform:uppercase;letter-spacing:1px;color:#7c8980;background:#f6f7f1;padding:16px 22px;font-weight:700}td{padding:19px 22px;border-top:1px solid #eef0e9;font-size:13px;color:#405249}tbody tr:hover{background:#fbfcf8}.rank-pill{display:inline-flex;width:31px;height:31px;border-radius:10px;align-items:center;justify-content:center;background:#edf4d9;color:#315640;font-weight:700}.business-name{font-weight:700;color:#203d32}.metric{font-weight:700;color:#214d3b}.empty-state{padding:54px 20px;text-align:center;color:#77837b;font-size:14px}.empty-icon{width:52px;height:52px;border-radius:16px;background:#f1f5e6;display:grid;place-items:center;margin:0 auto 14px;font-size:24px}
.cta{margin:38px auto 0;text-align:center;padding:30px 20px;background:#f4f5eb;border:1px solid #e9ecdf;border-radius:16px}.cta p{margin:0 0 14px;color:#51655a;font-size:14px}.cta .btn{padding:13px 19px;font-size:13px;background:var(--green);color:white}
.footer{background:#15352f;color:#dce8df;padding:27px 20px;text-align:center;font-size:12px}.footer p{margin:0}
@media(max-width:760px){.topbar{height:auto;min-height:70px;padding:15px 5%;flex-wrap:wrap;gap:14px}.nav{order:3;width:100%;margin:0;justify-content:space-between;gap:10px}.nav a{font-size:11px}.top-actions{margin-left:auto}.content-page{padding:54px 16px 70px}.table-head{padding:18px}.table-wrap{overflow-x:auto}table{min-width:650px}th,td{padding:15px 16px}.page-intro h1{font-size:43px}}
</style>
</head>
<body>
<header class="topbar">
 <a class="brand" href="/"><span class="brand-mark">♧</span><span>community<span class="brand-light">plate</span></span></a>
 <nav class="nav" aria-label="Main navigation">
  <a href="/">Home</a><a href="/#find-food">Find food</a><a href="/#dashboard">Dashboard</a><a class="active" href="/leaderboard.php" aria-current="page">Leaderboard</a>
 </nav>
 <div class="top-actions"><a class="btn btn-quiet" href="/#login">Log in</a><a class="btn btn-dark" href="/#get-started">Get started ↗</a></div>
</header>
<main class="content-page">
 <section class="page-intro">
  <div class="section-kicker">COMMUNITY IMPACT</div>
  <h1>Good food.<br><em>Great people.</em></h1>
  <p>Celebrating the local businesses helping good food go further. Every completed donation makes a difference.</p>
 </section>
 <section class="impact-card" aria-labelledby="leaderboard-title">
  <div class="table-head"><h2 id="leaderboard-title">🏆 Top community donors</h2><span>Top 10 contributors</span></div>
  <?php if ($pageError): ?>
   <div class="empty-state"><div class="empty-icon">🌿</div><?= leaderboard_escape($pageError) ?></div>
  <?php elseif (!$topDonors): ?>
   <div class="empty-state"><div class="empty-icon">🥗</div><strong>No completed donations yet</strong><br>Be the first to make a difference in your community.</div>
  <?php else: ?>
   <div class="table-wrap"><table>
    <thead><tr><th>Rank</th><th>Business</th><th>Location</th><th>Completed donations</th><th>Meals delivered</th></tr></thead>
    <tbody>
    <?php foreach ($topDonors as $index => $donor): ?>
     <tr>
      <td><span class="rank-pill"><?= (int)$index + 1 ?></span></td>
      <td class="business-name"><?= leaderboard_escape($donor['business_name'] ?? '') ?></td>
      <td><?= leaderboard_escape($donor['address'] ?? '') ?></td>
      <td class="metric"><?= (int)($donor['total_donations'] ?? 0) ?></td>
      <td><?= leaderboard_escape(leaderboard_meals($donor['meals'] ?? 0)) ?></td>
     </tr>
    <?php endforeach; ?>
    </tbody>
   </table></div>
  <?php endif; ?>
 </section>
 <section class="cta"><p>Have surplus food to share? Your business can help feed the community.</p><a class="btn" href="/#get-started">Become a food donor <span aria-hidden="true">→</span></a></section>
</main>
<footer class="footer"><p>© 2025 Community Plate. Good food goes further.</p></footer>
</body>
</html>
