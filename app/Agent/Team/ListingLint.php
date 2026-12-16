<?php

namespace App\Agent\Team;

final class ListingLint
{
    public static function check(string $title, string $name): array
    {
        $errors = [];
        $length = mb_strlen($title);
        if ($length > 70) {
            $errors[] = 'TITLE_TOO_LONG';
        }
        if (preg_match('/[\r\n]|\p{Extended_Pictographic}/u', $title)) {
            $errors[] = 'TITLE_FORMAT';
        }
        if (preg_match('/限时|抢购|包邮|促销|折扣|\b(?:free shipping|sale|buy now|discount|limited offer)\b/iu', $title)) {
            $errors[] = 'MOVE_TO_DESCRIPTION';
        }
        if (preg_match('/^(?=.*[A-Z]{4})[^a-z\p{Han}]+$/u', $title)) {
            $errors[] = 'ALL_CAPS';
        }
        $words = preg_split('/[^\pL\pN]+/u', mb_strtolower($title), -1, PREG_SPLIT_NO_EMPTY);
        foreach (array_count_values($words) as $word => $count) {
            if ($count >= 3 && mb_strlen((string) $word) > 1) {
                $errors[] = 'REPEAT_WORD';
                break;
            }
        }
        $terms = preg_split('/[^\pL\pN]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY);
        $terms = array_filter($terms, fn ($term) => mb_strlen($term) > 1 && ! is_numeric($term) && ! in_array($term, ['the', 'for', 'and', 'with'], true));
        $covered = false;
        foreach ($terms as $term) {
            if (in_array($term, $words, true) || (preg_match('/\p{Han}/u', $term) && str_contains($title, $term))) {
                $covered = true;
                break;
            }
        }
        if ($terms && ! $covered) {
            $errors[] = 'CORE_KEYWORD_MISSING';
        }

        return ['title_length' => $length, 'errors' => $errors, 'warnings' => $terms ? [] : ['KEYWORDS_MISSING']];
    }
}
