<?php
declare(strict_types=1);

namespace KramKit\PdfStudio\Model\Profile;

/** Most important rule first, then most specific, then oldest profile. */
class Matcher
{
    public function select(array $profiles, array $context): ?array
    {
        $best = null;
        $score = null;
        foreach ($profiles as $id => $config) {
            $specificity = 0;
            foreach (['type' => null, 'store_id' => 0, 'group_id' => -1, 'country' => '', 'payment_method' => ''] as $key => $any) {
                if ($config[$key] === $any) {
                    continue;
                }
                if (($context[$key] ?? null) !== $config[$key]) {
                    continue 2;
                }
                $specificity++;
            }
            $rank = [$config['priority'], $specificity, -(int)$id];
            if ($score === null || $rank > $score) {
                $best = $config;
                $score = $rank;
            }
        }
        return $best;
    }
}
