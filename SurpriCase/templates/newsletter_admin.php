<div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-4"><div><p class="eyebrow">Administration SurpriCase</p><h1 class="h2 mb-1">Statistiques et newsletters</h1><p class="text-secondary mb-0">Accès administrateur réservé au compte mthuet.pro@gmail.com.</p></div><a class="btn btn-outline-love" href="<?= $e($url('/mon-compte')) ?>">Mon compte</a></div>
<?php if ($notice): ?><div class="alert alert-success"><?= $e($notice) ?></div><?php endif ?>
<?php if ($error): ?><div class="alert alert-danger"><?= $e($error) ?></div><?php endif ?>
<section class="form-card mb-4"><div class="d-flex flex-wrap align-items-start justify-content-between gap-3"><div><p class="eyebrow">Maintenance du site</p><h2 class="h5">Mettre à jour SurpriCase</h2><p class="text-secondary mb-2">Cette action lance <code>git pull origin</code> depuis le dépôt parent, puis <code>php bin/console cache:clear --env=prod</code> depuis le dossier Symfony. Le cache est vidé uniquement si la mise à jour Git réussit.</p><p class="small text-secondary mb-0">Le serveur doit autoriser les commandes PHP et permettre à son utilisateur web d’accéder au dépôt Git.</p></div><form method="post" action="<?= $e($url('/administration/maintenance/mise-a-jour')) ?>" onsubmit="return window.confirm('Lancer git pull origin puis vider le cache de production ?')"><input type="hidden" name="_token" value="<?= $e($token) ?>"><button class="btn btn-love" type="submit">Mettre à jour et vider le cache</button></form></div></section>
<?php if ($maintenanceResult): ?><div class="alert <?= !empty($maintenanceResult['success']) ? 'alert-success' : 'alert-danger' ?>"><strong><?= !empty($maintenanceResult['success']) ? 'Opération terminée.' : 'La mise à jour a échoué.' ?></strong><pre class="mb-0 mt-2" style="white-space:pre-wrap;overflow-wrap:anywhere"><?= $e($maintenanceResult['output'] ?? '') ?></pre></div><?php endif ?>
<section class="mb-4"><h2 class="h5 mb-3">Activité commerciale agrégée</h2><div class="row g-3">
  <div class="col-6 col-lg-3"><article class="info-card h-100"><p>Calendriers créés</p><strong class="fs-3"><?= (int) $stats['calendar_count'] ?></strong></article></div>
  <div class="col-6 col-lg-3"><article class="info-card h-100"><p>Calendriers payés</p><strong class="fs-3"><?= (int) $stats['paid_calendar_count'] ?></strong></article></div>
  <div class="col-6 col-lg-3"><article class="info-card h-100"><p>Commandes payées</p><strong class="fs-3"><?= (int) $stats['paid_order_count'] ?></strong></article></div>
  <div class="col-6 col-lg-3"><article class="info-card h-100"><p>Commandes en attente</p><strong class="fs-3"><?= (int) $stats['pending_order_count'] ?></strong></article></div>
  <div class="col-6 col-lg-3"><article class="info-card h-100"><p>CA pr&eacute;visionnel si toutes les commandes actives sont pay&eacute;es</p><strong class="fs-4"><?= number_format($stats['forecast_revenue_cents'] / 100, 2, ',', ' ') ?> &euro;</strong><p class="small text-secondary mb-0">Hors commandes annul&eacute;es ou rembours&eacute;es. Taxes non configur&eacute;es.</p></article></div>
  <div class="col-6 col-lg-3"><article class="info-card h-100"><p>Reste &agrave; encaisser</p><strong class="fs-4"><?= number_format($stats['outstanding_revenue_cents'] / 100, 2, ',', ' ') ?> &euro;</strong><p class="small text-secondary mb-0">Commandes actives encore impay&eacute;es.</p></article></div>
  <div class="col-6 col-lg-3"><article class="info-card h-100"><p>CA d&eacute;j&agrave; encaiss&eacute;</p><strong class="fs-4"><?= number_format($stats['paid_revenue_cents'] / 100, 2, ',', ' ') ?> €</strong></article></div>
  <div class="col-6 col-lg-3"><article class="info-card h-100"><p>Abonnés actifs à la newsletter</p><strong class="fs-3"><?= (int) $stats['active_subscriber_count'] ?></strong></article></div>
</div></section>
<section class="form-card mb-4"><div class="d-flex flex-wrap justify-content-between align-items-start gap-3"><div><p class="eyebrow mb-1">Envois programm&eacute;s</p><h2 class="h5">Invitations pour demain &agrave; 9 h</h2><p class="text-secondary mb-0">Les invitations en attente sont conserv&eacute;es ici. La t&acirc;che planifi&eacute;e les enverra &agrave; l&#39;heure pr&eacute;vue ; le bouton permet de les envoyer toutes imm&eacute;diatement.</p></div><form method="post" action="<?= $e($url('/administration/invitations-programmees/envoyer')) ?>" onsubmit="return window.confirm('Envoyer maintenant les <?= (int) $queuedInvitationCount ?> invitation(s) programm&eacute;e(s) ?')"><input type="hidden" name="_token" value="<?= $e($token) ?>"><button class="btn btn-love" type="submit" <?= $queuedInvitationCount === 0 ? 'disabled' : '' ?>>Envoyer maintenant les <?= (int) $queuedInvitationCount ?> invitation(s)</button></form></div><?php if (!$scheduledInvitations): ?><p class="text-secondary mt-3 mb-0">Aucune invitation programm&eacute;e.</p><?php else: ?><div class="table-responsive mt-3"><table class="table align-middle"><thead><tr><th>Destinataire</th><th>Adresse e-mail</th><th>Envoi pr&eacute;vu</th><th>&Eacute;tat</th></tr></thead><tbody><?php foreach ($scheduledInvitations as $invitation): ?><tr><td><?= $e($invitation['recipient_first_name']) ?> <span class="small text-secondary">(de <?= $e($invitation['owner_name']) ?>)</span></td><td><?= $e($invitation['recipient_email']) ?></td><td><?= $e($invitation['scheduled_at']) ?> (heure de Paris)</td><td><?= $e($invitation['status'] === 'queued' ? 'En attente' : 'Envoi en cours') ?><?php if (!empty($invitation['error_message'])): ?><div class="small text-danger"><?= $e($invitation['error_message']) ?></div><?php endif ?></td></tr><?php endforeach ?></tbody></table></div><?php endif ?></section>
<section class="form-card mb-4"><h2 class="h5">Calendriers payés par formule</h2><?php if (!$planStats): ?><p class="text-secondary mb-0">Aucun calendrier payé pour le moment.</p><?php else: ?><ul class="list-group list-group-flush"><?php foreach ($planStats as $plan): ?><li class="list-group-item d-flex justify-content-between"><span>Formule <?= $e(ucfirst($plan['plan'])) ?></span><strong><?= (int) $plan['calendar_count'] ?></strong></li><?php endforeach ?></ul><?php endif ?></section>
<section class="form-card mb-4"><h2 class="h5">Rédiger une newsletter</h2><p class="text-secondary">Le message sera envoyé aux <strong><?= (int) $stats['active_subscriber_count'] ?> abonné(s) actif(s)</strong> avec le modèle SurpriCase et un lien de désabonnement personnalisé. L’envoi utilise PHPMailer.</p>
  <div class="ai-tools mb-3"><div class="d-flex flex-wrap align-items-center justify-content-between gap-2"><div><strong>Crédits IA : <?= number_format($aiBalance / 100, 2, ',', ' ') ?> €</strong><span class="small text-secondary"> · <?= (int) $aiBalance ?> boules de Noël</span><div class="credit-baubles" aria-label="<?= (int) $aiBalance ?> boules de Noël"><?php for ($i = 0; $i < $aiBalance; ++$i): ?><span></span><?php endfor ?></div></div><div class="d-flex align-items-center gap-2"><button type="button" class="btn btn-sm btn-outline-love" disabled aria-label="Recharge de crédits indisponible">+</button><span class="small text-secondary">Recharge bientôt disponible</span></div></div>
  <form method="post" class="mt-3"><input type="hidden" name="_token" value="<?= $e($token) ?>"><label class="form-label" for="newsletter-ai-prompt">Sujet et informations à inclure</label><textarea class="form-control" id="newsletter-ai-prompt" name="ai_prompt" rows="3" maxlength="2000" placeholder="Ex. Annoncer les nouveautés de décembre et remercier les premiers abonnés."><?= $e($aiPrompt ?? '') ?></textarea><button class="btn btn-outline-love mt-2" type="submit" name="action" value="ai_draft">Rédiger avec l’IA (1 boule)</button><p class="form-text mb-0">L’IA prépare un brouillon, elle ne l’envoie pas. Relisez-le puis enregistrez-le avant tout envoi.</p></form></div>
  <form method="post" class="vstack gap-3" data-newsletter-compose><input type="hidden" name="_token" value="<?= $e($token) ?>">
    <div><label class="form-label" for="campaign-subject">Objet</label><input class="form-control" id="campaign-subject" name="subject" value="<?= $e($draftSubject ?? '') ?>" maxlength="200" required></div>
    <div><label class="form-label" for="campaign-message">Message (texte ou HTML)</label><textarea class="form-control" id="campaign-message" name="message" rows="8" required><?= $e($draftMessage ?? '') ?></textarea><div class="form-text">Tu peux utiliser du HTML pour structurer le contenu. Balises acceptées : &lt;h2&gt;, &lt;h3&gt;, &lt;p&gt;, &lt;strong&gt;, &lt;ul&gt;, &lt;ol&gt;, &lt;li&gt; et &lt;br&gt;. Les attributs sont retirés pour sécuriser l’e-mail.</div></div>
    <div class="d-flex flex-wrap gap-2"><button class="btn btn-outline-love" type="submit" name="action" value="draft">Enregistrer le brouillon</button><button class="btn btn-love" type="submit" name="action" value="send" data-send-newsletter data-recipient-count="<?= (int) $stats['active_subscriber_count'] ?>">Envoyer aux <?= (int) $stats['active_subscriber_count'] ?> abonné(s)</button></div>
  </form>
  <section class="mt-4" aria-label="Aperçu de la newsletter">
    <h3 class="h6">Aperçu de l’e-mail</h3>
    <p class="small text-secondary">L’aperçu reprend le modèle envoyé. Le lien de désabonnement final sera personnalisé pour chaque abonné.</p>
    <div style="max-width:680px;margin:0 auto;padding:18px;background:#f7f2ef;border:1px solid #eadfda;border-radius:14px">
      <div class="small text-secondary mb-3"><strong>Objet :</strong> <span data-newsletter-preview-subject><?= $e(($draftSubject ?? '') !== '' ? $draftSubject : 'Objet de la newsletter') ?></span></div>
      <div style="max-width:600px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:14px;overflow:hidden;font-family:Arial,Helvetica,sans-serif;color:#30282a">
        <div style="padding:22px 28px;background:#9e3447;color:#fff;font-size:22px;font-weight:700">SurpriCase</div>
        <div style="padding:28px">
          <p style="margin:0 0 12px;color:#9e3447;font-size:12px;font-weight:700;letter-spacing:1.4px;text-transform:uppercase">La newsletter</p>
          <h4 style="margin:0 0 20px;font-size:24px;line-height:1.3;color:#30282a" data-newsletter-preview-heading><?= $e(($draftSubject ?? '') !== '' ? $draftSubject : 'Objet de la newsletter') ?></h4>
          <div style="font-size:16px;line-height:1.75;color:#51484b;white-space:pre-line" data-newsletter-preview-body><?= $e(($draftMessage ?? '') !== '' ? $draftMessage : 'Votre message apparaîtra ici.') ?></div>
        </div>
        <div style="padding:16px 28px;background:#f7f2ef;font-size:11px;line-height:1.5;color:#8a7d80;text-align:center"><span style="color:#766b6e;text-decoration:underline">Se désabonner</span></div>
      </div>
      <p class="small text-secondary text-center mt-3 mb-0">Cet e-mail a été envoyé automatiquement. Merci de ne pas y répondre.</p>
    </div>
  </section>
</section>
<section class="form-card mb-4"><h2 class="h5">Consommation de l’IA</h2><p>Coût estimé cumulé : <strong><?= number_format($aiCostEstimateUsdMicros / 1000000, 6, ',', ' ') ?> $ US</strong>. La liste conserve l’usage de chaque requête.</p><p class="small text-secondary">OpenAI renvoie le nombre de jetons par requête. Ce coût est calculé avec les tarifs du modèle; le tableau de bord OpenAI facture des montants agrégés, donc le total facturé peut différer (taxes, traitement ou tarifs actualisés).</p><?php if (!$aiUsage): ?><p class="text-secondary mb-0">Aucun appel IA enregistré.</p><?php else: ?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Date</th><th>Compte</th><th>Fonction</th><th>Calendrier</th><th>Modèle</th><th>Jetons entrée / sortie</th><th>Coût estimé</th></tr></thead><tbody><?php foreach ($aiUsage as $usage): ?><tr><td><?= $e($usage['created_at']) ?></td><td><?= $e($usage['email']) ?></td><td><?= $e($usage['feature']) ?></td><td><?= $usage['calendar_id'] ? (int) $usage['calendar_id'] : '—' ?></td><td><?= $e($usage['model'] ?? '—') ?></td><td><?= (int) $usage['input_tokens'] ?> / <?= (int) $usage['output_tokens'] ?></td><td><?php if ($usage['estimated_cost_usd_micros'] === null): ?>—<?php else: ?><?= number_format((int) $usage['estimated_cost_usd_micros'] / 1000000, 6, ',', ' ') ?> $<?php endif ?></td></tr><?php endforeach ?></tbody></table></div><?php endif ?></section>
<section class="form-card"><h2 class="h5">Historique des newsletters</h2><?php if (!$campaigns): ?><p class="text-secondary mb-0">Aucune newsletter enregistrée.</p><?php else: ?><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Objet</th><th>État</th><th>Destinataires</th><th>Envoyés</th><th>Échecs</th><th>Date</th></tr></thead><tbody><?php foreach ($campaigns as $campaign): ?><tr><td><?= $e($campaign['subject']) ?></td><td><?= $e($campaign['status']) ?></td><td><?= (int) $campaign['recipient_count'] ?></td><td><?= (int) $campaign['sent_count'] ?></td><td><?= (int) $campaign['failed_count'] ?></td><td><?= $e($campaign['sent_at'] ?: $campaign['created_at']) ?></td></tr><?php endforeach ?></tbody></table></div><?php endif ?><p class="small text-secondary mb-0">Les statistiques présentées sont agrégées. Aucun suivi des ouvertures ou des clics n’est activé.</p></section>
<script>
const newsletterForm=document.querySelector('[data-newsletter-compose]');
newsletterForm?.addEventListener('submit',function(event){const button=event.submitter;if(button?.matches('[data-send-newsletter]')&&!window.confirm('Envoyer cette newsletter à '+button.dataset.recipientCount+' abonné(s) actif(s) ?'))event.preventDefault();});
if(newsletterForm){
  const subject=newsletterForm.querySelector('#campaign-subject');
  const message=newsletterForm.querySelector('#campaign-message');
  const subjectPreview=document.querySelector('[data-newsletter-preview-subject]');
  const headingPreview=document.querySelector('[data-newsletter-preview-heading]');
  const bodyPreview=document.querySelector('[data-newsletter-preview-body]');
  const defaultSubject='Objet de la newsletter';
  const allowedNewsletterTags=new Set(['p','br','h1','h2','h3','h4','h5','h6','ul','ol','li','strong','b','em','i','u','blockquote','hr']);
  const newsletterPreviewStyles={h2:{margin:'26px 0 8px',fontSize:'20px',lineHeight:'1.4',color:'#30282a'},h3:{margin:'22px 0 8px',fontSize:'18px',lineHeight:'1.4',color:'#30282a'},p:{margin:'0 0 14px'}};
  const safeNewsletterHtml=(source)=>{
    const parsed=new DOMParser().parseFromString(source,'text/html');
    const output=document.createElement('div');
    const copySafeNode=(node,parent)=>{
      if(node.nodeType===Node.TEXT_NODE){parent.append(document.createTextNode(node.nodeValue||''));return;}
      if(node.nodeType!==Node.ELEMENT_NODE)return;
      const tag=node.tagName.toLowerCase();
      const destination=allowedNewsletterTags.has(tag)?document.createElement(tag):parent;
      if(destination!==parent&&newsletterPreviewStyles[tag])Object.assign(destination.style,newsletterPreviewStyles[tag]);
      for(const child of node.childNodes)copySafeNode(child,destination);
      if(destination!==parent)parent.append(destination);
    };
    for(const node of parsed.body.childNodes)copySafeNode(node,output);
    return output.innerHTML;
  };
  const isNewsletterHtml=(value)=>/<\/?(?:p|br|h[1-6]|ul|ol|li|strong|b|em|i|u|blockquote|hr)\b/i.test(value);
  const updateNewsletterPreview=()=>{
    const title=subject.value.trim()||defaultSubject;
    subjectPreview.textContent=title;
    headingPreview.textContent=title;
    const value=message.value||'Votre message apparaîtra ici.';
    if(isNewsletterHtml(value)){
      bodyPreview.innerHTML=safeNewsletterHtml(value);
      bodyPreview.style.whiteSpace='normal';
    }else{
      bodyPreview.textContent=value;
      bodyPreview.style.whiteSpace='pre-line';
    }
  };
  subject.addEventListener('input',updateNewsletterPreview);
  message.addEventListener('input',updateNewsletterPreview);
  updateNewsletterPreview();
}
</script>
