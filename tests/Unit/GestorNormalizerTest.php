<?php

namespace Tests\Unit;

use App\Services\Dashboard\DashboardStatsService;
use App\Support\GestorNormalizer;
use PHPUnit\Framework\TestCase;

class GestorNormalizerTest extends TestCase
{
    public function test_normalizes_u00a0_non_breaking_space(): void
    {
        $input = "LUPE\u{00A0}BASURTO";
        $normalized = GestorNormalizer::normalize($input);

        $this->assertSame('LUPE BASURTO', $normalized);
        $this->assertSame('4C555045204241535552544F', GestorNormalizer::toHex($normalized));
        $this->assertTrue(GestorNormalizer::needsNormalization($input));
        $this->assertFalse(GestorNormalizer::needsNormalization($normalized));
    }

    public function test_preserves_normal_spaces_and_collapses_duplicates(): void
    {
        $this->assertSame('LUPE BASURTO', GestorNormalizer::normalize('LUPE BASURTO'));
        $this->assertSame('LUPE BASURTO', GestorNormalizer::normalize('  LUPE    BASURTO   '));
        $this->assertSame('MARIA LUISA MORA', GestorNormalizer::normalize('MARIA   LUISA   MORA'));
    }

    public function test_normalizes_tabs_and_unicode_separators(): void
    {
        $input = "\u{FEFF}\tLUPE\u{2009}\u{202F}\u{3000}\u{200B}BASURTO\r\n";
        $this->assertSame('LUPE BASURTO', GestorNormalizer::normalize($input));
    }

    public function test_handles_null_and_empty_or_whitespace_only_values(): void
    {
        $this->assertNull(GestorNormalizer::normalize(null));
        $this->assertNull(GestorNormalizer::normalize(''));
        $this->assertNull(GestorNormalizer::normalize('   '));
        $this->assertNull(GestorNormalizer::normalize("\u{00A0}\t\u{3000}"));
        $this->assertSame('—', GestorNormalizer::normalizeForDisplay("\u{00A0}  "));
        $this->assertSame('', GestorNormalizer::key(null));
        $this->assertFalse(GestorNormalizer::needsNormalization(null));
    }

    public function test_preserves_accents_valid_characters_and_original_casing(): void
    {
        $this->assertSame('CECILIA CASTAÑEDA', GestorNormalizer::normalize("CECILIA\u{00A0}CASTAÑEDA"));
        $this->assertSame('Escall Perú', GestorNormalizer::normalize("  Escall\u{00A0}Perú  "));
        $this->assertSame('JYC-KPI', GestorNormalizer::normalize(' JYC-KPI '));
        $this->assertSame('José Ángel Núñez', GestorNormalizer::normalize("José\u{00A0}Ángel   Núñez"));
    }

    public function test_normalization_is_idempotent(): void
    {
        $samples = [
            "LUPE\u{00A0}BASURTO",
            "  Escall\u{00A0}\tPerú  ",
            'MARIA   LUISA MORA',
            "\u{00A0}",
            null,
        ];

        foreach ($samples as $sample) {
            $once = GestorNormalizer::normalize($sample);
            $twice = GestorNormalizer::normalize($once);
            $this->assertSame($once, $twice);
        }
    }

    public function test_consolidate_monthly_gestor_totals_accumulates_without_overwriting(): void
    {
        $rawBolsas = [
            'm2' => [
                ['nombre' => 'LUPE BASURTO', 'total' => 22950.00],
            ],
            'm1' => [
                ['nombre' => 'LUPE BASURTO', 'total' => 25900.00],
            ],
            'm0' => [
                ['nombre' => "LUPE\u{00A0}BASURTO", 'total' => 3300.00],
                ['nombre' => 'LUPE BASURTO', 'total' => 2025.00],
                ['nombre' => 'Lupe   Basurto', 'total' => 0.00],
            ],
        ];

        $result = DashboardStatsService::consolidateMonthlyGestorTotals($rawBolsas, 10);

        $this->assertCount(1, $result);
        $this->assertSame('LUPE BASURTO', $result[0]['nombre']);
        $this->assertSame(22950.0, round($result[0]['m2'], 2));
        $this->assertSame(25900.0, round($result[0]['m1'], 2));
        $this->assertSame(5325.0, round($result[0]['m0'], 2));
        $this->assertSame(54175.0, round($result[0]['total'], 2));
    }
}
