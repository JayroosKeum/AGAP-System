<?php

declare(strict_types=1);

/**
 * Single source of truth for Barangay Tumana canonical block / area options,
 * dropdown HTML rendering, legacy value preservation, and server-side validation.
 */
final class BlockOptions
{
    public const PLACEHOLDER = 'Select Block / Area...';
    public const EXTRA_NON_RESIDENT = 'Non-Resident';
    public const EXTRA_OUTSIDE_TUMANA = 'Outside Tumana';

    /** @var list<string> */
    public const CANONICAL = [
        'BLK 1',
        'BLK 2',
        'BLK 3',
        'BLK 4',
        'BLK 5',
        'BLK 6',
        'BLK 7',
        'BLK 8',
        'BLK 9',
        'BLK 10',
        'BLK 11',
        'BLK 12',
        'BLK 13-19',
        'BLK 14',
        'BLK 15',
        'BLK 16-69',
        'BLK 17',
        'BLK 18-21',
        'BLK 20',
        'BLK 22',
        'BLK 23',
        'BLK 24',
        'BLK 25',
        'BLK 26',
        'BLK 27',
        'BLK 28',
        'BLK 29',
        'BLK 30',
        'BLK 31-32',
        'BLK 33-36',
        'BLK 34-35',
        'BLK 35',
        'BLK 37',
        'BLK 38',
        'BLK 39-67',
        'BLK 40',
        'BLK 41',
        'BLK 42-44',
        'BLK 43',
        'BLK 45',
        'BLK 46',
        'BLK 47',
        'BLK 48',
        'BLK 50/51/56',
        'BLK 52',
        'BLK 53-54',
        'BLK 55',
        'BLK 58',
        'BLK 66',
        'BLK 68',
        'BLK 70-71',
        'BLK 72-73',
        'BLK 74-75',
        'BLK 76/78',
        'TUASON VILLE 1',
        'GACMAI, ROAD 3',
        'RIVENAI, ROAD 3',
        'SAMAKA JDR',
        'GREENFIELD',
        'ROAD 1-2',
        'IWAHIG',
        'LIWANAG',
        'DPNAI',
        'TWINVILLE',
        'DAISY ST.',
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return self::CANONICAL;
    }

    public static function isCanonical(string $value): bool
    {
        $trimmed = trim($value);
        return $trimmed !== '' && in_array($trimmed, self::CANONICAL, true);
    }

    /**
     * Validates a submitted block/area value against canonical options, allowed external options,
     * and any preserved legacy value(s) already stored on the target record.
     *
     * @param array{
     *   allowEmpty?: bool,
     *   allowNonResident?: bool,
     *   allowOutsideTumana?: bool,
     *   legacyValues?: list<string>
     * } $options
     */
    public static function isAllowed(?string $value, array $options = []): bool
    {
        $trimmed = trim((string) ($value ?? ''));
        $allowEmpty = (bool) ($options['allowEmpty'] ?? true);
        if ($trimmed === '') {
            return $allowEmpty;
        }
        if (self::isCanonical($trimmed)) {
            return true;
        }
        if (!empty($options['allowNonResident']) && $trimmed === self::EXTRA_NON_RESIDENT) {
            return true;
        }
        if (!empty($options['allowOutsideTumana']) && $trimmed === self::EXTRA_OUTSIDE_TUMANA) {
            return true;
        }
        foreach ((array) ($options['legacyValues'] ?? []) as $legacy) {
            if (is_string($legacy) && trim($legacy) !== '' && trim($legacy) === $trimmed) {
                return true;
            }
        }
        return false;
    }

    public static function validationMessage(string $fieldLabel = 'Block / Area'): string
    {
        return "Please select a valid {$fieldLabel} from the list.";
    }

    /**
     * Renders `<option>` markup using the canonical 65-item ordered list.
     *
     * @param array{
     *   filterMode?: bool,
     *   allLabel?: string,
     *   allValue?: string,
     *   placeholder?: string,
     *   placeholderEnAttr?: string,
     *   includeNonResident?: bool,
     *   nonResidentLabel?: string,
     *   includeOutsideTumana?: bool,
     *   outsideTumanaLabel?: string,
     *   outsideTumanaEnAttr?: string,
     *   allowLegacy?: bool
     * } $config
     */
    public static function renderSelectOptions(?string $selectedValue = '', array $config = []): string
    {
        $selected = trim((string) ($selectedValue ?? ''));
        $filterMode = !empty($config['filterMode']);
        $includeNonResident = !empty($config['includeNonResident']);
        $includeOutsideTumana = !empty($config['includeOutsideTumana']);
        $allowLegacy = array_key_exists('allowLegacy', $config) ? (bool) $config['allowLegacy'] : true;

        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $html = '';

        // Map Non-Resident to Outside Tumana only when Outside Tumana is the configured outside option (e.g., incident_purok).
        $effectiveSelected = $selected;
        if ($includeOutsideTumana && !$includeNonResident && $effectiveSelected === self::EXTRA_NON_RESIDENT) {
            $effectiveSelected = self::EXTRA_OUTSIDE_TUMANA;
        }

        if ($filterMode) {
            $allVal = (string) ($config['allValue'] ?? '');
            $allLbl = (string) ($config['allLabel'] ?? 'All Blocks / Areas');
            $isSel = ($effectiveSelected === $allVal) ? ' selected' : '';
            $html .= '<option value="' . $h($allVal) . '"' . $isSel . '>' . $h($allLbl) . '</option>' . "\n";
        } else {
            $placeholder = (string) ($config['placeholder'] ?? self::PLACEHOLDER);
            $enAttr = !empty($config['placeholderEnAttr'])
                ? ' data-en="' . $h((string) $config['placeholderEnAttr']) . '"'
                : '';
            $isPlaceholderSel = ($effectiveSelected === '') ? ' selected' : '';
            $html .= '<option value="" disabled' . $isPlaceholderSel . $enAttr . '>' . $h($placeholder) . '</option>' . "\n";
        }

        $matched = false;
        foreach (self::CANONICAL as $opt) {
            $isSel = ($effectiveSelected === $opt);
            if ($isSel) {
                $matched = true;
            }
            $html .= '<option value="' . $h($opt) . '"' . ($isSel ? ' selected' : '') . '>' . $h($opt) . '</option>' . "\n";
        }

        if ($includeNonResident) {
            $nrLabel = (string) ($config['nonResidentLabel'] ?? 'Non-Resident / Outside Tumana');
            $isSel = ($effectiveSelected === self::EXTRA_NON_RESIDENT);
            if ($isSel) {
                $matched = true;
            }
            $html .= '<option value="' . $h(self::EXTRA_NON_RESIDENT) . '"' . ($isSel ? ' selected' : '') . '>' . $h($nrLabel) . '</option>' . "\n";
        }

        if ($includeOutsideTumana) {
            $otLabel = (string) ($config['outsideTumanaLabel'] ?? 'Outside Tumana');
            $otEnAttr = !empty($config['outsideTumanaEnAttr'])
                ? ' data-en="' . $h((string) $config['outsideTumanaEnAttr']) . '"'
                : '';
            $isSel = ($effectiveSelected === self::EXTRA_OUTSIDE_TUMANA);
            if ($isSel) {
                $matched = true;
            }
            $html .= '<option value="' . $h(self::EXTRA_OUTSIDE_TUMANA) . '" id="purokOutsideTumanaOption"' . ($isSel ? ' selected' : '') . $otEnAttr . '>' . $h($otLabel) . '</option>' . "\n";
        }

        if ($allowLegacy && $effectiveSelected !== '' && !$matched) {
            $html .= '<option value="' . $h($effectiveSelected) . '" data-legacy-option="1" selected>' . $h($effectiveSelected) . ' (Legacy value)</option>' . "\n";
        }

        return $html;
    }

    /** Emits shared JS globals + script include for client-side dropdown helpers. */
    public static function emitClientAssets(string $assetPrefix = '../../assets/js/'): void
    {
        $json = json_encode(self::CANONICAL, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $jsPath = __DIR__ . '/../../frontend/assets/js/block-options.js';
        $ver = is_file($jsPath) ? (string) filemtime($jsPath) : '1';
        echo "<script>window.AGAP_BLOCK_OPTIONS = {$json};</script>\n";
        echo '<script src="' . htmlspecialchars($assetPrefix . 'block-options.js?v=' . $ver, ENT_QUOTES, 'UTF-8') . '"></script>' . "\n";
    }
}
