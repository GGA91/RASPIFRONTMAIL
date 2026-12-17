</main>

<footer>
    RASPIFRONTMAIL — <?= h(t('commun.supervision_interne')) ?>
    | <?= h(dateLocale(gmdate('Y-m-d H:i:s'))) ?>

    <?php if ($actualisationAuto ?? true): ?>
        | <?= h(t('commun.actualisation', ['secondes' => 60])) ?>
    <?php endif; ?>
</footer>

</body>
</html>
