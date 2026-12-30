<?php $theme = brand_theme(); ?>
<style>
  :root {
    --brand: <?= e($theme['primary']) ?>;
    --brand-dark: <?= e($theme['deep']) ?>;
    --brand-deep: <?= e($theme['deep']) ?>;
    --brand-soft: <?= e($theme['soft']) ?>;
    --brand-hover: <?= e($theme['hover']) ?>;
    --brand-rgb: <?= e($theme['rgb']) ?>;
    --brand-glow: rgba(<?= e($theme['rgb']) ?>, 0.35);
    --pw: <?= e($theme['primary']) ?>;
    --pw-soft: <?= e($theme['soft']) ?>;
    --th-bg: <?= e($theme['soft']) ?>;
    --th-ink: <?= e($theme['deep']) ?>;
    --th-line: <?= e($theme['primary']) ?>;
  }
</style>
