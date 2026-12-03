{{--
    Shown while the portal is in maintenance (php artisan down). Self-contained
    -- no layout, no database, no external files -- because it is served while
    the rest of the app is switched off. Put the site down with
        php artisan down --render="errors::503" --retry=300
    so this page is rendered once, up front, and served without booting the app.
--}}
@php
    try { $school = trim((string) institution_name()); } catch (\Throwable $e) { $school = ''; }
    $school = $school !== '' ? $school : config('app.name');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $school }} — Moving to a new server</title>
<style>
  *, *::before, *::after { box-sizing: border-box; }
  body {
    margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
    padding: 24px; background: #eef3f9; color: #1d2733;
    font-family: "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; line-height: 1.55;
  }
  .card {
    max-width: 560px; width: 100%; background: #fff; border-radius: 10px;
    box-shadow: 0 8px 30px rgba(20, 60, 110, 0.12); overflow: hidden;
  }
  .band { background: #1565c0; color: #fff; padding: 22px 28px; }
  .band .school { font-size: 13px; letter-spacing: 1.5px; text-transform: uppercase; opacity: 0.9; }
  .band h1 { margin: 6px 0 0; font-size: 24px; line-height: 1.25; font-weight: 700; }
  .body { padding: 24px 28px 26px; }
  .body p { margin: 0 0 14px; font-size: 16px; }
  .ok {
    display: flex; gap: 10px; align-items: flex-start; background: #edf7ee; color: #1e5e2a;
    border-radius: 8px; padding: 12px 14px; font-size: 15px; margin: 18px 0;
  }
  .ok b { white-space: nowrap; }
  .fr { border-top: 1px solid #e3e8ee; margin-top: 20px; padding-top: 16px; color: #4a5866; }
  .fr p { font-size: 14.5px; margin-bottom: 8px; }
  .foot { font-size: 13px; color: #6b7785; margin-top: 18px; }
</style>
</head>
<body>
<main class="card">
  <div class="band">
    <div class="school">{{ $school }}</div>
    <h1>We are moving the portal to a new server</h1>
  </div>
  <div class="body">
    <p>The school portal is closed for a short while as we move it to a new, faster
       and more secure server. This is planned work, not a fault.</p>
    <div class="ok"><b>✓</b><span>All your information — results, fees, payments and documents —
       is safe and is being moved with the portal. Nothing needs to be done on your part.</span></div>
    <p>The portal will be back later today. Please check again in a little while.</p>

    <div class="fr">
      <p><strong>Nous déménageons le portail vers un nouveau serveur.</strong></p>
      <p>Le portail est fermé pour un court moment, le temps de le transférer vers un
         serveur plus rapide et plus sûr. Il s'agit d'une opération prévue, pas d'une panne.
         Toutes vos informations sont en sécurité. Le portail sera de retour plus tard aujourd'hui.</p>
    </div>

    <div class="foot">Thank you for your patience. — The {{ $school }} administration</div>
  </div>
</main>
</body>
</html>
