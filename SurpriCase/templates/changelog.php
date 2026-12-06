<section class="page-heading mb-4">
  <p class="eyebrow">SurpriCase v<?= $e($appVersion) ?></p>
  <h1 class="display-6">Journal des modifications</h1>
  <p class="lead text-secondary">Les principales évolutions du site, de sa création à aujourd’hui.</p>
</section>

<div class="vstack gap-3">
  <?php foreach ($releases as $release): ?>
    <article class="form-card">
      <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2">
        <h2 class="h5 mb-0">Version <?= $e($release['version']) ?></h2>
        <time class="small text-secondary" datetime="<?= $e($release['date']) ?>"><?= (new DateTimeImmutable($release['date']))->format('d/m/Y') ?></time>
      </div>
      <p class="mb-0 mt-2"><?= $e($release['summary']) ?></p>
    </article>
  <?php endforeach ?>
</div>

<section class="form-card mt-4">
  <h2 class="h5">Comment les versions évoluent</h2>
  <p class="mb-0 text-secondary">Le premier nombre correspond à une évolution majeure, le deuxième à l’ajout d’une fonctionnalité, et le troisième à une correction. Chaque version publiée est associée à un tag Git de la forme <code>vX.Y.Z</code>.</p>
</section>
