<?php
/**
 * Games you can play: the daily-challenge games on games.johnandrestrujillo.com, with a screenshot each and one tap to
 * play. Sits right under the hero, so a visitor can try something before reading on.
 *
 * @var array<string, mixed> $c
 * @var callable $e
 * @var callable $asset
 */
$g = $c['games'];
?>
<section class="section wrap games" id="games" aria-labelledby="games-title">
  <div class="section__head">
    <h2 class="section__title" id="games-title"><?= $e($g['title']) ?></h2>
    <p class="section__intro"><?= $e($g['intro']) ?></p>
  </div>
  <ul class="games__list">
    <?php foreach ($g['items'] as $item): ?>
    <li class="game">
      <a class="game__shot" href="<?= $e($item['url']) ?>" data-cta="play_<?= $e(str_replace('-', '_', $item['id'])) ?>" data-loc="games" tabindex="-1" aria-hidden="true">
        <img src="<?= $e($asset($item['img'])) ?>" width="640" height="480" loading="lazy" alt="">
        <span class="game__badge"><?= $e($item['badge']) ?></span>
      </a>
      <div class="game__body">
        <h3 class="game__title"><?= $e($item['title']) ?></h3>
        <p class="game__text"><?= $e($item['text']) ?></p>
        <p class="game__actions">
          <a class="button button--primary" href="<?= $e($item['url']) ?>" data-cta="play_<?= $e(str_replace('-', '_', $item['id'])) ?>" data-loc="games" aria-label="<?= $e($g['play'] . ' ' . $item['title']) ?>"><?= $e($g['play']) ?></a>
          <a href="<?= $e($item['source']) ?>" data-cta="game_source" data-loc="games"><?= $e($g['source']) ?></a>
        </p>
      </div>
    </li>
    <?php endforeach; ?>
  </ul>
  <p class="games__all"><a href="https://games.johnandrestrujillo.com/?utm_source=portfolio&amp;utm_medium=home" data-cta="games_all" data-loc="games"><?= $e($g['all']) ?></a></p>
</section>
