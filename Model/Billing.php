<?php
namespace Kanboard\Plugin\Tally\Model;

use DateTimeImmutable;
use DateTimeZone;

final class Billing
{
    public const CURRENCIES = [
        'AED'=>2, 'AUD'=>2, 'BRL'=>2, 'CAD'=>2, 'CHF'=>2, 'CLP'=>0, 'CNY'=>2, 'CZK'=>2,
        'DKK'=>2, 'EUR'=>2, 'GBP'=>2, 'HKD'=>2, 'HUF'=>2, 'IDR'=>2, 'ILS'=>2, 'INR'=>2,
        'JPY'=>0, 'KRW'=>0, 'KWD'=>3, 'MXN'=>2, 'MYR'=>2, 'NOK'=>2, 'NZD'=>2, 'PHP'=>2,
        'PLN'=>2, 'SEK'=>2, 'SGD'=>2, 'THB'=>2, 'TRY'=>2, 'TWD'=>2, 'USD'=>2, 'VND'=>0, 'ZAR'=>2,
    ];
    public const CHARGES = ['weekly'=>52, 'monthly'=>12, 'quarterly'=>4, 'yearly'=>1];

    public static function parse(array $data): ?array
    {
        foreach (['name','currency','amount','cycle','renewal','notice'] as $field) {
            if (!is_string($data[$field] ?? null)) {
                return null;
            }
        }
        $name = trim($data['name']);
        $amount = trim($data['amount']);
        $currency = $data['currency'];
        $day = $data['renewal'];
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 80
            || preg_match('/[[:cntrl:]]/', $name) || !isset(self::CURRENCIES[$currency], self::CHARGES[$data['cycle']])
            || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $day, $date)
            || !checkdate($date[2], $date[3], $date[1])
            || !preg_match('/^[0-9]{1,3}$/D', $data['notice']) || (int)$data['notice'] > 365
            || !preg_match('/^([0-9]{1,9})(?:\.([0-9]{1,3}))?$/D', $amount, $parts)) {
            return null;
        }
        $digits = self::CURRENCIES[$currency];
        // Digits past the currency's precision are accepted only as zeros, so JPY 900.00 is 900.
        $fraction = $parts[2] ?? '';
        if (trim(substr($fraction, $digits), '0') !== '') {
            return null;
        }
        $fraction = substr($fraction, 0, $digits);
        return [
            'name'=>$name, 'currency'=>$currency, 'cycle'=>$data['cycle'],
            'amount_minor'=>(int)($parts[1].str_pad($fraction, $digits, '0')),
            'renewal'=>$day, 'anchor_day'=>(int)$date[3], 'notice'=>(int)$data['notice'],
        ];
    }

    public static function format(int $amount, string $currency): string
    {
        $digits = self::CURRENCIES[$currency];
        $value = str_pad((string)$amount, $digits+1, '0', STR_PAD_LEFT);
        return $digits ? substr($value, 0, -$digits).'.'.substr($value, -$digits) : $value;
    }

    public static function dates(string $renewal, int $notice): array
    {
        $deadline = (new DateTimeImmutable($renewal, new DateTimeZone('UTC')))->modify("-$notice days");
        return ['deadline'=>$deadline->format('Y-m-d'), 'review_day'=>$deadline->modify('-1 day')->format('Y-m-d')];
    }

    public static function advance(string $day, string $cycle, int $anchor, string $today): string
    {
        // Calendar dates have no time of day. Only native task timestamps need a time zone.
        $utc = new DateTimeZone('UTC');
        $from = new DateTimeImmutable($day, $utc);
        $now = new DateTimeImmutable(max($day, $today), $utc);
        if ($cycle === 'weekly') {
            $weeks = intdiv($from->diff($now)->days, 7) + 1;
            return $from->modify("+$weeks weeks")->format('Y-m-d');
        }
        $step = intdiv(12, self::CHARGES[$cycle]);
        $months = 12 * ($now->format('Y') - $from->format('Y')) + $now->format('n') - $from->format('n');
        $offset = max(1, intdiv($months, $step)) * $step;
        $first = $from->modify('first day of this month');
        do {
            $target = $first->modify("+$offset months");
            $next = $target->format('Y-m-').sprintf('%02d', min($anchor, (int)$target->format('t')));
            $offset += $step;
        } while (strlen($next) === 10 && $next <= $today);
        return $next;
    }
}
