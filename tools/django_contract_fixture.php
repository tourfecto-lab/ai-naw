<?php
/** Generate the real PHP edge protocol for the Django contract test. No database or network access. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$map = require dirname(__DIR__).'/app/Config/project_classmap.php';
spl_autoload_register(static function (string $class) use ($map): void {
    if (isset($map[$class])) require_once $map[$class];
});

final class DjangoContractFixtureDatabase
{
    public function __construct(private bool $withdrawn = false) {}

    public function query(string $sql, array $params = []): array
    {
        $query = strtolower($sql);
        if (str_contains($query, 'information_schema.tables')) {
            return str_contains($query, "table_name='seo_expert_tasks'") || str_contains($query, "table_name='seo_external_locale_maps'") ? [['present'=>1]] : [];
        }
        if (str_contains($query, 'information_schema.columns') || str_contains($query, 'auto_seo_applied_fixes')
            || str_contains($query, 'from seo_expert_sites') || str_contains($query, 'from ai_articles')) return [];
        if (str_contains($query, 'seo_external_locale_maps')) return $this->withdrawn ? [] : [['map_json'=>json_encode(['en-GB'=>'https://trips.example/trips/red-sea/','de-DE'=>'https://trips.example/de/rotes-meer/']),'replace_existing'=>false]];
        if (str_contains($query, "kind='metadata'")) {
            if ($this->withdrawn) return [];
            return [
                ['page_path'=>'/trips/red-sea/', 'field_name'=>'title', 'expected_value'=>'Red Sea Diving Trips | Example Liveaboards'],
                ['page_path'=>'/trips/red-sea/', 'field_name'=>'description', 'expected_value'=>'Explore confirmed Red Sea diving trips and practical information from Example Liveaboards. Review the itinerary before booking.'],
                ['page_path'=>'/trips/red-sea/', 'field_name'=>'jsonld', 'expected_value'=>json_encode(['@context'=>'https://schema.org','@type'=>'TouristTrip','name'=>'Red Sea diving trips','url'=>'https://trips.example/trips/red-sea/'])],
                ['page_path'=>'/trips/red-sea/', 'field_name'=>'link_fix', 'expected_value'=>json_encode([['from'=>'https://trips.example/old-trip/','to'=>'https://trips.example/trips/red-sea/']])],
            ];
        }
        if (str_contains($query, "status='reverted'")) {
            $slugs = $this->withdrawn ? ['withdrawn-guide', 'red-sea-diving-guide'] : ['withdrawn-guide'];
            return array_map(static fn($slug)=>['published_url'=>'https://trips.example/guides/'.$slug,'evidence_json'=>json_encode(['publication_visibility'=>['state'=>'withdrawn']])], $slugs);
        }
        if (str_contains($query, "kind='content'")) {
            if ($this->withdrawn) return [];
            return [[
                'id'=>41, 'title'=>'Planning a Red Sea diving trip',
                'expected_value'=>"## Plan your diving trip\n\nRead the [confirmed trip information](https://trips.example/trips/red-sea/) before choosing your departure.\n\n## What should I check?\n\nConfirm the itinerary with the operator before booking.",
                'published_url'=>'https://trips.example/guides/red-sea-diving-guide',
                'updated_at'=>'2026-11-02 10:00:00',
                'before_json'=>json_encode(['article_published_at'=>'2026-11-01','article_links'=>[['url'=>'https://trips.example/trips/red-sea/','title'=>'Red Sea diving trips']]]),
            ]];
        }
        throw new RuntimeException('Unexpected edge protocol query in fixture');
    }
}

$rules = EdgeRules::rulesFor(new DjangoContractFixtureDatabase(in_array('--withdraw', $argv, true)), 41, 'trips.example');
echo json_encode(['success'=>true,'data'=>['version'=>EdgeRules::version($rules),'rules'=>$rules]], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
