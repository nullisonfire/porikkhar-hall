<?php
namespace App\Support;
/** Translates Laravel's English validation messages to Bangla templates so
 *  the 422 envelope carries errors (en) + errors_bn for every field. */
class BilingualValidation {
    /** @param array<string,list<string>> $errors @return array<string,list<string>> */
    public static function translate(array $errors): array {
        $out = [];
        foreach ($errors as $field => $messages) {
            $out[$field] = array_map(fn ($m) => self::one((string) $m, (string) $field), $messages);
        }
        return $out;
    }
    private static function one(string $m, string $field): string {
        $label = str_replace('_', ' ', preg_replace('/\.\d+/', '', $field));
        $rules = [
            '/is required/i' => "‘{$label}’ তথ্যটি আবশ্যক।",
            '/must be a valid email/i' => "‘{$label}’ একটি সঠিক ইমেইল ঠিকানা হতে হবে।",
            '/has already been taken/i' => "এই ‘{$label}’ ইতিমধ্যে ব্যবহৃত হয়েছে।",
            '/confirmation does not match/i' => "‘{$label}’ নিশ্চিতকরণ মিলছে না।",
            '/must be at least (\d+)/i' => "‘{$label}’ কমপক্ষে $1 হতে হবে।",
            '/must not be greater than (\d+)/i' => "‘{$label}’ $1-এর বেশি হতে পারবে না।",
            '/must be a number/i' => "‘{$label}’ একটি সংখ্যা হতে হবে।",
            '/must be an integer/i' => "‘{$label}’ একটি পূর্ণসংখ্যা হতে হবে।",
            '/must be true or false/i' => "‘{$label}’ সত্য বা মিথ্যা হতে হবে।",
            '/is not a valid date/i' => "‘{$label}’ একটি সঠিক তারিখ হতে হবে।",
            '/selected .* is invalid/i' => "নির্বাচিত ‘{$label}’ সঠিক নয়।",
            '/format is invalid/i' => "‘{$label}’-এর ফরম্যাট সঠিক নয়।",
            '/must be a string/i' => "‘{$label}’ লেখা হতে হবে।",
            '/must be an array/i' => "‘{$label}’ একটি তালিকা হতে হবে।",
        ];
        foreach ($rules as $pattern => $bn) {
            if (preg_match($pattern, $m, $mm)) {
                return str_replace('$1', $mm[1] ?? '', $bn);
            }
        }
        return "‘{$label}’ তথ্যটি সঠিকভাবে দিন।";
    }
}
