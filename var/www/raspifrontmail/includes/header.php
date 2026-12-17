<?php require_once __DIR__ . "/fonctions.php"; ?>
<!DOCTYPE html>
<html lang="<?= h(langueCourante()) ?>" dir="<?= h(parametresLangue()['direction']) ?>">
<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <meta name="robots" content="noindex,nofollow">

    <?php if ($actualisationAuto ?? true): ?>
        <meta http-equiv="refresh" content="60">
    <?php endif; ?>

    <title><?= h($titre ?? 'FRONTMAIL') ?></title>

    <link rel="stylesheet" href="/css/style.css">
</head>

<body>

<header style="cursor: pointer;"
        onclick="window.location.href='/index.php';"
        title="<?= h(t('commun.retour_accueil')) ?>"
        role="link"
        tabindex="0"
        onkeydown="if(event.key === 'Enter') window.location.href='/index.php';">

    <h1>FRONTMAIL</h1>
    <p><?= h(t('commun.description')) ?></p>

</header>

<?php if (($afficherMenu ?? true) && isset($_SESSION['utilisateur_id'])): ?>
    <?php require __DIR__ . '/menu.php'; ?>
<?php endif; ?>

<main>
