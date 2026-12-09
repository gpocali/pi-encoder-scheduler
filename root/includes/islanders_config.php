<?php
/**
 * Configuration for NY Islanders broadcast schedule sync (WRHU & SPEV).
 */

return [
    'source' => 'nhl_nyi',
    'team_abbrev' => 'NYI',
    'schedule_endpoint_template' => 'https://api-web.nhle.com/v1/club-schedule-season/{team}/{season}',
    'timezone' => 'America/New_York',
    'priority' => 2, // 2 = High priority in pi-encoder-scheduler
    'pregame_minutes' => 15,
    'duration_minutes' => 210, // 3.5 hours from event start (15m pregame + 3h15m game window)
    'tags' => ['WRHU', 'SPEV'],
    'asset_filename' => 'Islanders-Powered-By-WRHU.jpg',
    'sport_key' => 'nhl_islanders',
    'game_types' => [1, 2, 3], // 1 = Preseason, 2 = Regular Season, 3 = Playoffs

    // Canonical NHL team names and matching aliases for adopting existing schedule entries.
    'teams' => [
        'ANA' => [
            'full_name' => 'Anaheim Ducks',
            'aliases' => ['ana', 'anaheim', 'ducks', 'anaheim ducks'],
        ],
        'BOS' => [
            'full_name' => 'Boston Bruins',
            'aliases' => ['bos', 'boston', 'bruins', 'boston bruins'],
        ],
        'BUF' => [
            'full_name' => 'Buffalo Sabres',
            'aliases' => ['buf', 'buffalo', 'sabres', 'buffalo sabres'],
        ],
        'CAR' => [
            'full_name' => 'Carolina Hurricanes',
            'aliases' => ['car', 'carolina', 'hurricanes', 'canes', 'carolina hurricanes'],
        ],
        'CBJ' => [
            'full_name' => 'Columbus Blue Jackets',
            'aliases' => ['cbj', 'clb', 'columbus', 'blue jackets', 'jackets', 'columbus blue jackets'],
        ],
        'CGY' => [
            'full_name' => 'Calgary Flames',
            'aliases' => ['cgy', 'cal', 'calgary', 'flames', 'calgary flames'],
        ],
        'CHI' => [
            'full_name' => 'Chicago Blackhawks',
            'aliases' => ['chi', 'chicago', 'blackhawks', 'hawks', 'chicago blackhawks'],
        ],
        'COL' => [
            'full_name' => 'Colorado Avalanche',
            'aliases' => ['col', 'colorado', 'avalanche', 'avs', 'colorado avalanche'],
        ],
        'DAL' => [
            'full_name' => 'Dallas Stars',
            'aliases' => ['dal', 'dallas', 'stars', 'dallas stars'],
        ],
        'DET' => [
            'full_name' => 'Detroit Red Wings',
            'aliases' => ['det', 'detroit', 'red wings', 'wings', 'detroit red wings'],
        ],
        'EDM' => [
            'full_name' => 'Edmonton Oilers',
            'aliases' => ['edm', 'edmonton', 'oilers', 'edmonton oilers'],
        ],
        'FLA' => [
            'full_name' => 'Florida Panthers',
            'aliases' => ['fla', 'flo', 'florida', 'panthers', 'florida panthers'],
        ],
        'LAK' => [
            'full_name' => 'Los Angeles Kings',
            'aliases' => ['lak', 'la', 'los angeles', 'la kings', 'kings', 'los angeles kings'],
        ],
        'MIN' => [
            'full_name' => 'Minnesota Wild',
            'aliases' => ['min', 'minnesota', 'wild', 'minnesota wild'],
        ],
        'MTL' => [
            'full_name' => 'Montreal Canadiens',
            'aliases' => ['mtl', 'mon', 'montreal', 'montréal', 'canadiens', 'montreal canadiens', 'montréal canadiens', 'habs'],
        ],
        'NJD' => [
            'full_name' => 'New Jersey Devils',
            'aliases' => ['njd', 'nj', 'new jersey', 'nj devils', 'devils', 'new jersey devils'],
        ],
        'NSH' => [
            'full_name' => 'Nashville Predators',
            'aliases' => ['nsh', 'nas', 'nashville', 'predators', 'preds', 'nashville predators'],
        ],
        'NYI' => [
            'full_name' => 'New York Islanders',
            'aliases' => ['nyi', 'ny islanders', 'new york islanders', 'islanders', 'isles'],
        ],
        'NYR' => [
            'full_name' => 'New York Rangers',
            'aliases' => ['nyr', 'ny rangers', 'new york rangers', 'rangers'],
        ],
        'OTT' => [
            'full_name' => 'Ottawa Senators',
            'aliases' => ['ott', 'ottawa', 'senators', 'sens', 'ottawa senators'],
        ],
        'PHI' => [
            'full_name' => 'Philadelphia Flyers',
            'aliases' => ['phi', 'philadelphia', 'philly', 'flyers', 'philadelphia flyers'],
        ],
        'PIT' => [
            'full_name' => 'Pittsburgh Penguins',
            'aliases' => ['pit', 'pittsburgh', 'penguins', 'pens', 'pittsburgh penguins'],
        ],
        'SEA' => [
            'full_name' => 'Seattle Kraken',
            'aliases' => ['sea', 'seattle', 'kraken', 'seattle kraken'],
        ],
        'SJS' => [
            'full_name' => 'San Jose Sharks',
            'aliases' => ['sjs', 'sj', 'san jose', 'sharks', 'san jose sharks'],
        ],
        'STL' => [
            'full_name' => 'St. Louis Blues',
            'aliases' => ['stl', 'st louis', 'st. louis', 'saint louis', 'blues', 'st. louis blues', 'st louis blues'],
        ],
        'TBL' => [
            'full_name' => 'Tampa Bay Lightning',
            'aliases' => ['tbl', 'tb', 'tampa', 'tampa bay', 'lightning', 'bolts', 'tampa bay lightning'],
        ],
        'TOR' => [
            'full_name' => 'Toronto Maple Leafs',
            'aliases' => ['tor', 'toronto', 'maple leafs', 'leafs', 'toronto maple leafs'],
        ],
        'UTA' => [
            'full_name' => 'Utah Mammoth',
            'aliases' => ['uta', 'utah', 'mammoth', 'utah mammoth', 'utah hc', 'utah hockey club', 'hockey club'],
        ],
        'VAN' => [
            'full_name' => 'Vancouver Canucks',
            'aliases' => ['van', 'vancouver', 'canucks', 'vancouver canucks'],
        ],
        'VGK' => [
            'full_name' => 'Vegas Golden Knights',
            'aliases' => ['vgk', 'lv', 'las vegas', 'vegas', 'golden knights', 'knights', 'vegas golden knights'],
        ],
        'WPG' => [
            'full_name' => 'Winnipeg Jets',
            'aliases' => ['wpg', 'win', 'winnipeg', 'jets', 'winnipeg jets'],
        ],
        'WSH' => [
            'full_name' => 'Washington Capitals',
            'aliases' => ['wsh', 'was', 'washington', 'capitals', 'caps', 'washington capitals'],
        ],
        'ARI' => [
            'full_name' => 'Arizona Coyotes',
            'aliases' => ['ari', 'arizona', 'coyotes', 'arizona coyotes'],
        ],
    ],
];
