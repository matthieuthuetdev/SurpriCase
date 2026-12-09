<?php
$maintenanceEscape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$endText = $end > 0 ? (new DateTimeImmutable('@'.$end))->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y à H\hi') : 'prochainement';
$targetJson = json_encode($target, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
$pollJson = json_encode($pollUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
$recipientPrefixJson = json_encode(rtrim(str_replace('/maintenance/status', '', $pollUrl), '/').'/cadeau/', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
?>
<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Maintenance — SurpriCase</title>
<style>
:root{color-scheme:light}*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:radial-gradient(ellipse at 12% 10%,#f6dce0 0,transparent 36%),linear-gradient(145deg,#fffaf7,#f6efea);color:#38282c;font:16px/1.6 system-ui,-apple-system,Segoe UI,sans-serif}.card{width:min(720px,100%);padding:clamp(26px,5vw,52px);border:1px solid #ecd7d8;border-radius:26px;background:#fff;box-shadow:0 24px 80px #5e23321c}.brand{font-weight:800;letter-spacing:.08em;color:#9e3447}.icon{display:grid;place-items:center;width:68px;height:68px;margin-top:30px;border-radius:20px;background:#fff1ed;color:#9e3447;font-size:30px}.badge{display:inline-block;margin-top:24px;padding:5px 12px;border-radius:999px;background:#f9e9eb;color:#9e3447;font-size:13px;font-weight:700;letter-spacing:.07em;text-transform:uppercase}h1{margin:12px 0;font-size:clamp(29px,5vw,42px);line-height:1.15;letter-spacing:-.03em}.intro,.muted{color:#706368}.end{margin:24px 0 7px;padding:14px 17px;border-radius:14px;background:#fff8f5;color:#6b3b46}.countdown-label{margin:25px 0 4px;color:#817277;font-size:13px}.countdown{font-size:clamp(25px,6vw,36px);font-weight:800;font-variant-numeric:tabular-nums;color:#9e3447}.spinner{display:inline-block;width:10px;height:10px;margin-right:8px;border-radius:50%;background:#c78b4b;box-shadow:0 0 0 5px #f8eddf;animation:pulse 1.4s infinite}@keyframes pulse{50%{box-shadow:0 0 0 9px #f8eddf55}}.updates{margin-top:30px;padding-top:22px;border-top:1px solid #f0e5e3}.updates h2{font-size:17px}.updates ul{list-style:none;padding:0;margin:0}.updates li{display:flex;justify-content:space-between;gap:12px;padding:10px 0;border-bottom:1px solid #f4ecea}.updates small{white-space:nowrap;color:#90858a}.foot{margin-top:26px;color:#958a8d;font-size:13px}
</style></head><body><main class="card"><div class="brand">SurpriCase</div><div class="icon" aria-hidden="true">✦</div><div class="badge"><span class="spinner"></span>Maintenance en cours</div><h1>Nous revenons très vite.</h1><p class="intro">Le site est momentanément indisponible pendant une courte intervention. Merci de patienter, la reprise est prévue pour l’heure indiquée ci-dessous.</p><div class="end">Fin estimée : <strong><?= $maintenanceEscape($endText) ?></strong><div class="muted">Raison de l’intervention : <?= $maintenanceEscape($reason !== '' ? $reason : 'Intervention technique') ?></div></div>
<?php if ($end > 0): ?><p class="countdown-label">Temps restant estimé</p><div id="countdown" class="countdown" aria-live="polite">Calcul…</div><?php endif ?>
<section class="updates" id="updates" <?= $updates ? '' : 'hidden' ?>><h2>Suivi des interventions</h2><ul id="update-list"><?php foreach (array_slice(array_reverse($updates), 0, 20) as $update): ?><li><span><?= $maintenanceEscape($update['message'] ?? '') ?></span><small><?= $maintenanceEscape($update['at'] ?? '') ?></small></li><?php endforeach ?></ul></section>
<p class="foot">Cette page se met à jour automatiquement. Vous serez ramené à la page souhaitée dès que SurpriCase sera de nouveau disponible.</p></main>
<script>
(() => {
  const target = <?= $targetJson ?>, endpoint = <?= $pollJson ?>, recipientPrefix = <?= $recipientPrefixJson ?>, countdown = document.getElementById('countdown');
  let endAt = <?= $end ?>;
  function drawCountdown() {
    if (!countdown || !endAt) return;
    const seconds = Math.max(0, endAt - Math.floor(Date.now() / 1000));
    const days = Math.floor(seconds / 86400), hours = Math.floor(seconds % 86400 / 3600), minutes = Math.floor(seconds % 3600 / 60), rest = seconds % 60;
    countdown.textContent = `${days ? `${days} j ` : ''}${String(hours).padStart(2, '0')} h ${String(minutes).padStart(2, '0')} min ${String(rest).padStart(2, '0')} s`;
  }
  drawCountdown(); window.setInterval(drawCountdown, 1000);
  async function check() {
    try {
      const response = await fetch(endpoint, {cache: 'no-store', headers: {'Accept': 'application/json'}});
      const state = await response.json();
      if (!state.maintenance || state.bypassed) { window.location.replace(target); return; }
      if (state.allowRecipients && new URL(target, window.location.href).pathname.startsWith(recipientPrefix)) { window.location.replace(target); return; }
      if (state.endsAt && countdown) { endAt = Number(state.endsAt); drawCountdown(); }
      if (Array.isArray(state.updates)) {
        const section = document.getElementById('updates'), list = document.getElementById('update-list');
        if (section && list && state.updates.length) {
          section.hidden = false; list.replaceChildren();
          state.updates.slice(-20).reverse().forEach(update => {
            const row = document.createElement('li'), message = document.createElement('span'), date = document.createElement('small');
            message.textContent = update.message || ''; date.textContent = update.at || ''; row.append(message, date); list.append(row);
          });
        }
      }
    } catch (error) {}
    window.setTimeout(check, 3000);
  }
  window.setTimeout(check, 1200);
})();
</script></body></html>
