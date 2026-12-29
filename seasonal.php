<?php
declare(strict_types=1);

/**
 * Saisonales Gimmick im Seitenkopf (aktuell: Neujahr).
 *
 * Zwischen dem 29.12. und dem 2.1. (Zeitzone Europe/Zurich) zeigt der Kopf
 * funkelnde Sterne am Logo und einen kleinen Chip mit Countdown bzw. Neujahrsgruss.
 * Ein Klick auf den Chip startet ein kurzes Feuerwerk; um Mitternacht
 * startet es auf einer offenen Seite von selbst. Danach verschwindet alles
 * wieder – ohne Release.
 *
 * Konfiguration (config.php / storage/config.local.php):
 *   'seasonal' => 'auto'     // Standard: nur im Zeitraum
 *   'seasonal' => 'off'      // nie
 *   'seasonal' => 'newyear'  // immer (zum Testen; ausserhalb des Zeitraums gilt der 30.12.)
 */

require_once __DIR__ . '/functions.php';

const SEASONAL_TZ = 'Europe/Zurich';

/**
 * Liefert die Neujahrs-Daten oder null, wenn gerade keine Saison ist.
 *
 * @return array{year:int, daysLeft:int, phase:string, targetMs:int}|null
 *         phase: before (bis Silvester, daysLeft 0 = heute Nacht) | after (ab Mitternacht)
 */
function seasonalNewYear(array $config, ?DateTimeImmutable $now = null): ?array
{
    $mode = $config['seasonal'] ?? 'auto';
    if ($mode === 'off' || $mode === false) {
        return null;
    }
    $tz = new DateTimeZone(SEASONAL_TZ);
    $now = ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
    $year = (int) $now->format('Y');
    $month = (int) $now->format('n');
    $day = (int) $now->format('j');

    $inWindow = ($month === 12 && $day >= 29) || ($month === 1 && $day <= 2);
    if (!$inWindow) {
        if ($mode !== 'newyear') {
            return null;
        }
        $now = new DateTimeImmutable($year . '-12-30 12:00:00', $tz);
        $month = 12;
    }

    if ($month === 12) {
        $newYear = (int) $now->format('Y') + 1;
        $target = new DateTimeImmutable($newYear . '-01-01 00:00:00', $tz);
        $today = $now->setTime(0, 0);
        $left = max(0, (int) $today->diff($target)->days - 1);
        return ['year' => $newYear, 'daysLeft' => $left, 'phase' => 'before', 'targetMs' => $target->getTimestamp() * 1000];
    }
    $target = new DateTimeImmutable($now->format('Y') . '-01-01 00:00:00', $tz);
    return ['year' => (int) $now->format('Y'), 'daysLeft' => 0, 'phase' => 'after', 'targetMs' => $target->getTimestamp() * 1000];
}

/** Text des Chips für die aktuelle Sprache. */
function seasonalNewYearLabel(array $ny): string
{
    if ($ny['phase'] === 'after') {
        return t('season.ny.happy', [$ny['year']]);
    }
    if ($ny['daysLeft'] === 0) {
        return t('season.ny.tonight', [$ny['year']]);
    }
    return $ny['daysLeft'] === 1
        ? t('season.ny.day1', [$ny['year']])
        : t('season.ny.days', [$ny['daysLeft'], $ny['year']]);
}

/**
 * Funkelnde Sterne, die über dem Logo liegen (reines Dekor, aria-hidden).
 */
function seasonalLogoSparks(): string
{
    $star = 'M0 -5 L1.3 -1.3 L5 0 L1.3 1.3 L0 5 L-1.3 1.3 L-5 0 L-1.3 -1.3 Z';
    return '<svg class="season-sparks" width="40" height="34" viewBox="0 0 40 34" aria-hidden="true">'
        . '<path class="season-star s1" transform="translate(33 6)" d="' . $star . '"></path>'
        . '<path class="season-star s2" transform="translate(6 4) scale(.7)" d="' . $star . '"></path>'
        . '<path class="season-star s3" transform="translate(37 24) scale(.55)" d="' . $star . '"></path>'
        . '</svg>';
}

/**
 * Chip neben dem Logo plus Einbindung von CSS/JS. Leer ausserhalb der Saison.
 */
function renderSeasonalChip(array $config): string
{
    $ny = seasonalNewYear($config);
    if ($ny === null) {
        return '';
    }
    $label = htmlspecialchars(seasonalNewYearLabel($ny));
    $happy = htmlspecialchars(t('season.ny.happy', [$ny['year']]));
    $title = htmlspecialchars(t('season.ny.click'));
    return '<link rel="stylesheet" href="' . htmlspecialchars(assetUrl('seasonal.css')) . "\">\n"
        . '<button type="button" class="season-chip" data-phase="' . $ny['phase'] . '" data-target="' . $ny['targetMs'] . '"'
        . ' data-happy="' . $happy . '" title="' . $title . '" aria-label="' . $title . '">'
        . '<span aria-hidden="true">🎆</span> <span class="season-chip-text">' . $label . '</span></button>'
        . '<script src="' . htmlspecialchars(assetUrl('seasonal.js')) . "\" defer></script>\n";
}
