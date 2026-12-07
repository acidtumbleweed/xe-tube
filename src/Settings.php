<?php

namespace XeTube;

/**
 * The person's settings (rows in `settings`): adult content (off until they turn it on and confirm they're 18 or
 * older), categories hidden from the home page, how often sources are read again, the categories they picked
 * (`Taste::Favorites`), and whether the first-start question was answered.
 */
final class Settings
{
    public const REFRESH_CHOICES = [1, 3, 6, 12, 24];

    public function __construct(private Db $db, private Taste $taste)
    {
    }

    public function Adult(): bool
    {
        return (bool)$this->db->Setting('adult', false);
    }

    /**
     * Whether they've confirmed they're 18 or older once (turning adult content on in Settings). From then on the top
     * bar's 18+ button shows and hides it in one click, without asking again.
     */
    public function AgeConfirmed(): bool
    {
        return (bool)$this->db->Setting('age_confirmed', false) || $this->Adult();
    }

    /** Whether show pages ask TVmaze for seasons and episodes (only a show's name is sent). On unless turned off. */
    /** Whether Sources offers iptv-org's community playlists (`Lineup::IPTV_ORG`); off until the person turns it on. */
    public function IptvOrg(): bool
    {
        return (bool)$this->db->Setting('iptv_org', false);
    }

    public function TvMaze(): bool
    {
        return (bool)$this->db->Setting('tvmaze', true);
    }

    /** @return list<string> */
    public function HiddenCategories(): array
    {
        return array_values(array_filter((array)$this->db->Setting('hidden_categories', []), fn($c) => Categories::Exists((string)$c)));
    }

    public function All(): array
    {
        return [
            'adult' => $this->Adult(),
            'ageConfirmed' => $this->AgeConfirmed(),
            'hiddenCategories' => $this->HiddenCategories(),
            'refreshHours' => (int)$this->db->Setting('refresh_hours', Sources::REFRESH_HOURS),
            'refreshChoices' => self::REFRESH_CHOICES,
            'favorites' => $this->taste->Favorites(),
            'onboarded' => (bool)$this->db->Setting('onboarded', false),
            'tvHours' => (int)$this->db->Setting('tv_hours', Tv::DEFAULT_HOURS),
            'tvHoursChoices' => Tv::HOURS,
            'tvAds' => (int)$this->db->Setting('tv_ads', Tv::DEFAULT_ADS),
            'tvAdsChoices' => Tv::ADS,
            'tvMode' => (string)$this->db->Setting('tv_mode', 'absorb'),
            'tvmaze' => $this->TvMaze(),
            'iptv_org' => $this->IptvOrg(),
            'libraryKey' => self::Mask((string)$this->db->Setting('library_key', '')),
            'libraryOutside' => (bool)$this->db->Setting('library_outside', false),
        ];
    }

    /** A key for people: only its last four characters ('' = none kept). */
    public static function Mask(string $key): string
    {
        return $key === '' ? '' : '••••' . substr($key, -4);
    }

    /**
     * $f: adult (+ confirm_age = true to turn it on the first time; remembered as `age_confirmed`), hidden_categories, refresh_hours, favorites, onboarded, tv_hours,
     * tv_ads, tv_mode, tvmaze, library_key (checked with the library first; '' = forget it). Only the keys given change.
     */
    public function Save(array $f): array
    {
        if (array_key_exists('adult', $f))
        {
            $on = (bool)$f['adult'];
            if ($on && !$this->AgeConfirmed() && empty($f['confirm_age']))
                throw new SourceError('Confirm that you are 18 or older to turn adult content on.');
            if ($on)
                $this->db->SetSetting('age_confirmed', true);
            $this->db->SetSetting('adult', $on);
        }
        if (array_key_exists('hidden_categories', $f))
            $this->db->SetSetting('hidden_categories', array_values(array_unique(array_filter(array_map('strval', (array)$f['hidden_categories']), [Categories::class, 'Exists']))));
        if (array_key_exists('refresh_hours', $f))
        {
            $h = (int)$f['refresh_hours'];
            if (!in_array($h, self::REFRESH_CHOICES, true))
                throw new SourceError('Pick how often from the list.');
            $this->db->SetSetting('refresh_hours', $h);
        }
        if (array_key_exists('favorites', $f))
            $this->taste->SetFavorites((array)$f['favorites']);
        foreach (['tv_hours' => Tv::HOURS, 'tv_ads' => Tv::ADS] as $key => $choices)
            if (array_key_exists($key, $f))
            {
                if (!in_array((int)$f[$key], $choices, true))
                    throw new SourceError('Pick from the list.');
                $this->db->SetSetting($key, (int)$f[$key]);
            }
        if (array_key_exists('tv_mode', $f))
        {
            if (!in_array($f['tv_mode'], Tv::MODES, true))
                throw new SourceError('Pick from the list.');
            $this->db->SetSetting('tv_mode', $f['tv_mode']);
        }
        if (array_key_exists('iptv_org', $f))
            $this->db->SetSetting('iptv_org', (bool)$f['iptv_org']);
        if (array_key_exists('tvmaze', $f))
            $this->db->SetSetting('tvmaze', (bool)$f['tvmaze']);
        if (array_key_exists('library_key', $f))
        {
            // The one RapidAPI key every library source uses: tried once before it's kept; '' forgets it.
            $key = trim((string)$f['library_key']);
            if ($key !== '')
                \XeTube\Fetch\Library::Try($key);
            $this->db->SetSetting('library_key', $key);
        }
        if (array_key_exists('library_outside', $f))
            $this->db->SetSetting('library_outside', (bool)$f['library_outside']);
        if (array_key_exists('onboarded', $f))
            $this->db->SetSetting('onboarded', (bool)$f['onboarded']);
        return $this->All();
    }
}
