<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Illuminate\Contracts\Session\Session;

/**
 * AN-07, AN-08: the one-time mark of requests that were just placed in this session. The «Спасибо» page takes it, so a
 * reload, a link from an e-mail or another device sends nothing to Metrika.
 */
final class PurchaseFlag
{
    public const KEY = 'analytics.purchase';

    public function __construct(private readonly Session $session) {}

    /**
     * @param  list<string>  $uuids
     */
    public function put(array $uuids): void
    {
        $this->session->put(self::KEY, array_slice(array_values(array_unique([...$this->all(), ...$uuids])), -10));
    }

    /**
     * Takes the marks of the shown requests.
     *
     * @param  list<string>  $uuids
     * @return list<string> those of them that were marked
     */
    public function pull(array $uuids): array
    {
        $marked = $this->all();
        $taken = array_values(array_intersect($uuids, $marked));

        if ($taken !== []) {
            $this->session->put(self::KEY, array_values(array_diff($marked, $taken)));
        }

        return $taken;
    }

    /**
     * @return list<string>
     */
    private function all(): array
    {
        return array_values(array_filter((array) $this->session->get(self::KEY, []), is_string(...)));
    }
}
