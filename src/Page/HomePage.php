<?php
declare(strict_types=1);

namespace ScriptFUSION\Steam250\SiteGenerator\Page;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use ScriptFUSION\Porter\Import\Import;
use ScriptFUSION\Porter\Porter;
use ScriptFUSION\Porter\Provider\Steam\Resource\GetAppAssets;
use ScriptFUSION\Porter\Provider\Steam\Resource\ScrapeAppDetails;
use ScriptFUSION\Steam250\Shared\Tag\KeystoneTagChooser;
use ScriptFUSION\Steam250\SiteGenerator\Database\Queries;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\AnnualRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\DiscountRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\FreeRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\GameOfTheDayRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\GlobalTopSellersRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\HiddenGemsRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\MostPlayedRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\RollingWeekRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\TagRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\Top250Ranking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\TrendRanking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Impl\UsdUnder5Ranking;
use ScriptFUSION\Steam250\SiteGenerator\Ranking\Ranking;

class HomePage extends StaticPage implements PreviousDatabaseAware
{
    use PreviousDatabase;

    /** @var Ranking[] */
    private array $rankings;

    private int $rankingCount;

    private const UPCOMING_SALE_WINDOW_SECONDS = 14 * 24 * 60 * 60;

    private const APP_MEDIA_MAP = [
        TrendRanking::class => 'library_hero',
        GameOfTheDayRanking::class => 'library_hero',
        GlobalTopSellersRanking::class => 'library_hero',
        RollingWeekRanking::class => 'hero_capsule',
        MostPlayedRanking::class => 'hero_capsule',
        HiddenGemsRanking::class => 'hero_capsule',
        AnnualRanking::class => 'library_capsule',
    ];

    public function __construct(
        private readonly Connection $database,
        private readonly Connection $appMediaCache,
        private readonly Porter $porter,
        private readonly LoggerInterface $logger,
        array $rankings,
        int $rankingCount,
    ) {
        parent::__construct($database);

        $this->rankings = $rankings;
        $this->rankingCount = $rankingCount;

        $this->setTemplate('home');
    }

    public static function getStaticId(): string
    {
        return 'index';
    }

    public function export(): array
    {
        $rankings = array_combine(
            array_map(fn ($r) => $r->getId(), $this->rankings),
            array_map(
                fn (Ranking $ranking) =>
                    [
                        'apps' => $apps = Queries::fetchRankedList(
                            $this->database,
                            $ranking,
                            $this->prevDb,
                            $ranking instanceof AnnualRanking ? 20 : 10,
                        )
                            |> (fn ($apps) => $ranking instanceof TagRanking ? $apps : $this->applyKeystoneTag($apps))
                            |> (fn ($apps) => $ranking instanceof Top250Ranking ? $this->applyBlurb($apps) : $apps),
                    ] + compact('ranking')
                    + $this->fetchAppMedia(self::APP_MEDIA_MAP[$ranking::class] ?? null, $apps, $ranking->getId()),
                $this->rankings
            )
        );

        $stories = Queries::fetchStories($this->database);
        $hashes = $this->fetchAppMedia('library_hero', $stories, 'Stories');
        array_walk($stories, static fn (&$story) => $story['media_hash'] = $hashes['app_media'][$story['app_id']]);
        $stories = self::addSaleStory(
            $stories,
            Queries::fetchSale($this->database),
            new \DateTimeImmutable(),
        );

        return parent::export() + compact('rankings', 'stories') +
            [
                'total_games' => Queries::countGames($this->database),
                'total_rankings' => $this->rankingCount,
                'total_days' => new \DateTimeImmutable('Nov 25 2017')->diff(new \DateTime())->days,
            ]
        ;
    }

    private static function addSaleStory(array $stories, ?array $sale, \DateTimeImmutable $now): array
    {
        if ($sale === null) {
            return $stories;
        }

        $timezone = new \DateTimeZone('America/Los_Angeles');
        $start = (new \DateTimeImmutable($sale['start']))->setTimezone($timezone);
        $end = (new \DateTimeImmutable($sale['end']))->setTimezone($timezone);
        $nowTimestamp = $now->getTimestamp();
        $startTimestamp = $start->getTimestamp();

        if ($startTimestamp <= $nowTimestamp && $nowTimestamp < $end->getTimestamp()) {
            $active = true;
        } elseif (
            $startTimestamp > $nowTimestamp
            && $startTimestamp <= $nowTimestamp + self::UPCOMING_SALE_WINDOW_SECONDS
        ) {
            $active = false;
        } else {
            return $stories;
        }

        $remainingMilliseconds = max(
            0,
            ($active ? $end : $start)->getTimestamp() * 1000 - (int)$now->format('Uv'),
        );
        $remaining = intdiv($remainingMilliseconds, 1000);
        $days = intdiv($remaining, 24 * 60 * 60);
        $hours = intdiv($remaining, 60 * 60) % 24;
        $minutes = intdiv($remaining, 60) % 60;
        $seconds = $remaining % 60;
        $milliseconds = $remainingMilliseconds % 1000;
        $units = [
            'days' => $days,
            'hours' => $hours,
            'minutes' => $minutes,
            'seconds' => $seconds,
            'milliseconds' => $milliseconds,
        ];
        $highlight = array_find_key($units, static fn (int $value): bool => $value > 0);
        $leadingZeros = array_slice(
            $units,
            0,
            $highlight === null ? count($units) : array_search($highlight, array_keys($units), true),
        );

        $saleStory = [
            'label' => $active ? 'Active Sale' : 'Upcoming Sale',
            'headline' => $sale['name'],
            'summary' => 'The official Steam seasonal sale brings discounts across the store.',
            'sale' => [
                'active' => $active,
                'start' => $start,
                'end' => $end,
                'countdown' => [
                    'days' => $days,
                    'hours' => $hours,
                    'minutes' => $minutes,
                    'seconds' => $seconds,
                    'milliseconds' => $milliseconds,
                    'milliseconds_visible' => $remainingMilliseconds > 0
                        && $remainingMilliseconds <= 24 * 60 * 60 * 1000,
                    'highlight' => $highlight,
                    'leading_zeros' => $leadingZeros,
                    'urgent' => $remainingMilliseconds > 0 && $remainingMilliseconds <= 6 * 60 * 60 * 1000,
                    'compact' => sprintf('%dd %02dh', $days, $hours),
                ],
            ],
        ];

        if ($active) {
            array_unshift($stories, $saleStory);
        } else {
            $stories[] = $saleStory;
        }

        return $stories;
    }

    private function applyKeystoneTag(array $apps): array
    {
        foreach ($apps as &$app) {
            $app['keystone_tag'] = KeystoneTagChooser::choose(
                Queries::fetchAppTags($this->database, $app['id'])
            )['name'];
        }

        return $apps;
    }

    private function applyBlurb($apps): array
    {
        // Fetch cached blurb if available.
        if (!$blurb = $this->appMediaCache->executeQuery(
            'SELECT blurb FROM app_media WHERE app_id = ?',
            [$appId = $apps[0]['id']]
        )->fetchOne()) {
            $this->logger->info("Fetching blurb for #$appId.", ['page' => $this]);
            $result = $this->porter->importOne(new Import(new ScrapeAppDetails($appId = $apps[0]['id'])));

            $blurb = $result['blurb'];

            $this->appMediaCache->executeStatement("
                INSERT INTO app_media (app_id, blurb) VALUES (?, ?)
                    ON CONFLICT (app_id) DO UPDATE SET
                        blurb = excluded.blurb
                ",
                [$appId, $blurb]
            );
        }

        $apps[0]['blurb'] = $blurb;

        return $apps;
    }

    private function fetchAppMedia(?string $mediaClass, array $apps, string $groupName): array
    {
        if (!$apps || !$mediaClass) {
            return [];
        }

        // Check if media links are already cached.
        $cachedMedia = $this->appMediaCache->executeQuery(
            "SELECT app_id, $mediaClass FROM app_media WHERE app_id IN (?) AND $mediaClass IS NOT NULL",
            [$appIds = array_map(fn ($app) => $app['app_id'] ?? $app['id'], $apps)],
            [ArrayParameterType::INTEGER],
        )->fetchAllKeyValue();

        if ($missing = array_diff_key(array_flip($appIds), $cachedMedia)) {
            $this->logger->info(
                "Downloading media links for \"$groupName\" ("
                    . implode(', ', array_keys($missing)) . ').',
                ['page' => $this]
            );

            // Download media links.
            $response = $this->porter->import(new Import(new GetAppAssets(array_keys($missing))));

            // Cache media links.
            foreach ($response as $app) {
                $this->appMediaCache->executeStatement("
                    INSERT INTO app_media (app_id, $mediaClass) VALUES (?, ?)
                        ON CONFLICT (app_id) DO UPDATE SET
                            $mediaClass = excluded.$mediaClass
                    ",
                    [$app['id'], $media[$app['id']] = $app['assets'][$mediaClass]]
                );
            }
        }

        return ['app_media' => $cachedMedia + ($media ?? [])];
    }

    public static function getRankings(): array
    {
        return [
            GameOfTheDayRanking::class,
            GlobalTopSellersRanking::class,
			TrendRanking::class,
			HiddenGemsRanking::class,
			date('Y'),
			RollingWeekRanking::class,
			MostPlayedRanking::class,
			UsdUnder5Ranking::class,
            DiscountRanking::class,
            FreeRanking::class,
            'hentai',
            'co-op',
            'simulation',
            '2d',
            'gore',
            'roguelike',
            'dating_sim',
            'sandbox',
            'card_game',
            'family_friendly',
            'controller',
            'rpg',
        ];
    }
}
