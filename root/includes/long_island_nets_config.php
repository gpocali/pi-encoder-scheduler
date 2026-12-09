<?php
/**
 * Configuration for Long Island Nets home broadcast schedule sync (WRHU & HAWC).
 */

return [
    'source' => 'gleague_lin',
    'schedule_endpoint_template' => 'https://stats.gleague.nba.com/stats/scheduleleaguev2?LeagueID=20&Season={season}',
    'team_tricode' => 'LIN',
    'team_id' => 1612709921,
    'nassau_coliseum_only' => true,
    'home_arena_patterns' => [
        '/\bnassau\b/i',
        '/\bcoliseum\b/i',
    ],
    'home_arena_city' => 'Uniondale',
    'home_arena_state' => 'NY',
    'timezone' => 'America/New_York',
    'priority' => 1, // 1 = Low priority in pi-encoder-scheduler
    'pregame_minutes' => 15,
    'duration_minutes' => 150, // 2.5 hours total (15m pregame + 2h15m game window)
    'tags' => ['WRHU', 'HAWC'],
    'graphic_filename' => 'long_island_nets_wrhu.png',
    'asset_display_name' => 'Long Island Nets - Powered by WRHU',
    'sport_key' => 'gleague_lin',

    // Canonical NBA G League team names and matching aliases for formatting & adopting existing entries.
    'teams' => [
        'AUS' => [
            'full_name' => 'Austin Spurs',
            'aliases' => ['aus', 'austin', 'spurs', 'austin spurs'],
        ],
        'CCG' => [
            'full_name' => 'Capital City Go-Go',
            'aliases' => ['ccg', 'capital city', 'go-go', 'gogo', 'capital city go-go'],
        ],
        'CLC' => [
            'full_name' => 'Cleveland Charge',
            'aliases' => ['clc', 'cle', 'cleveland', 'charge', 'cleveland charge'],
        ],
        'CPS' => [
            'full_name' => 'College Park Skyhawks',
            'aliases' => ['cps', 'college park', 'skyhawks', 'college park skyhawks'],
        ],
        'CVL' => [
            'full_name' => 'Coachella Valley Lakers',
            'aliases' => ['cvl', 'coachella valley', 'lakers', 'coachella valley lakers', 'sbl', 'south bay', 'south bay lakers'],
        ],
        'DEL' => [
            'full_name' => 'Delaware Blue Coats',
            'aliases' => ['del', 'delaware', 'blue coats', 'delaware blue coats'],
        ],
        'GBO' => [
            'full_name' => 'Greensboro Swarm',
            'aliases' => ['gbo', 'greensboro', 'swarm', 'greensboro swarm'],
        ],
        'GRG' => [
            'full_name' => 'Grand Rapids Gold',
            'aliases' => ['grg', 'grand rapids', 'gold', 'grand rapids gold'],
        ],
        'IWA' => [
            'full_name' => 'Iowa Wolves',
            'aliases' => ['iwa', 'iowa', 'wolves', 'iowa wolves'],
        ],
        'LIN' => [
            'full_name' => 'Long Island Nets',
            'aliases' => ['lin', 'li', 'long island', 'nets', 'li nets', 'long island nets'],
        ],
        'LTN' => [
            'full_name' => 'Laketown Squadron',
            'aliases' => ['ltn', 'laketown', 'squadron', 'laketown squadron', 'bhm', 'birmingham', 'birmingham squadron'],
        ],
        'MCC' => [
            'full_name' => 'Motor City Cruise',
            'aliases' => ['mcc', 'motor city', 'detroit', 'cruise', 'motor city cruise'],
        ],
        'MHU' => [
            'full_name' => 'Memphis Hustle',
            'aliases' => ['mhu', 'mem', 'memphis', 'hustle', 'memphis hustle'],
        ],
        'MNE' => [
            'full_name' => 'Maine Celtics',
            'aliases' => ['mne', 'maine', 'celtics', 'maine celtics'],
        ],
        'MXC' => [
            'full_name' => 'Mexico City Capitanes',
            'aliases' => ['mxc', 'mexico city', 'capitanes', 'mexico city capitanes'],
        ],
        'NOB' => [
            'full_name' => 'Noblesville Boom',
            'aliases' => ['nob', 'noblesville', 'boom', 'noblesville boom', 'ima', 'indiana mad ants', 'mad ants'],
        ],
        'OKL' => [
            'full_name' => 'Oklahoma City Blue',
            'aliases' => ['okl', 'okc', 'oklahoma city', 'blue', 'oklahoma city blue', 'okc blue'],
        ],
        'OSC' => [
            'full_name' => 'Osceola Magic',
            'aliases' => ['osc', 'osceola', 'magic', 'osceola magic'],
        ],
        'RAP' => [
            'full_name' => 'Raptors 905',
            'aliases' => ['rap', 'raptors', '905', 'raptors 905', 'toronto'],
        ],
        'RCR' => [
            'full_name' => 'Rip City Remix',
            'aliases' => ['rcr', 'rip city', 'remix', 'rip city remix', 'portland'],
        ],
        'RGV' => [
            'full_name' => 'Rio Grande Valley Vipers',
            'aliases' => ['rgv', 'rio grande valley', 'vipers', 'rio grande valley vipers'],
        ],
        'SCW' => [
            'full_name' => 'Santa Cruz Warriors',
            'aliases' => ['scw', 'santa cruz', 'warriors', 'santa cruz warriors'],
        ],
        'SDC' => [
            'full_name' => 'San Diego Clippers',
            'aliases' => ['sdc', 'san diego', 'clippers', 'san diego clippers'],
        ],
        'SLC' => [
            'full_name' => 'Salt Lake City Stars',
            'aliases' => ['slc', 'salt lake city', 'stars', 'salt lake city stars'],
        ],
        'STO' => [
            'full_name' => 'Stockton Kings',
            'aliases' => ['sto', 'stockton', 'kings', 'stockton kings'],
        ],
        'SXF' => [
            'full_name' => 'Sioux Falls Skyforce',
            'aliases' => ['sxf', 'sioux falls', 'skyforce', 'sioux falls skyforce'],
        ],
        'TEX' => [
            'full_name' => 'Texas Legends',
            'aliases' => ['tex', 'texas', 'legends', 'texas legends'],
        ],
        'VAL' => [
            'full_name' => 'Valley Suns',
            'aliases' => ['val', 'valley', 'suns', 'valley suns'],
        ],
        'WCB' => [
            'full_name' => 'Windy City Bulls',
            'aliases' => ['wcb', 'windy city', 'bulls', 'windy city bulls'],
        ],
        'WES' => [
            'full_name' => 'Westchester Knicks',
            'aliases' => ['wes', 'wck', 'westchester', 'knicks', 'westchester knicks'],
        ],
        'WIS' => [
            'full_name' => 'Wisconsin Herd',
            'aliases' => ['wis', 'wisconsin', 'herd', 'wisconsin herd'],
        ],
    ],
];
