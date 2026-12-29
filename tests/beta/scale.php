<?php
/** Disposable WordPress only. Creates and removes a uniquely named fixture. */
use SoftPro\Stagetrace\{Jobs,Store,Profile};
if (wp_get_environment_type() !== 'local' || getenv('STAGETRACE_DISPOSABLE') !== 'YES') {
    throw new RuntimeException('Use a disposable local site.');
}
global $wpdb;
$name = 'stlab_' . bin2hex(random_bytes(5));
$table = $wpdb->prefix . $name;
if ($wpdb->query($wpdb->prepare('CREATE TABLE %i (id BIGINT UNSIGNED NOT NULL PRIMARY KEY, body TEXT NOT NULL)', $table)) === false) {
    throw new RuntimeException('Could not prepare fixture.');
}
try {
    for ($i=0; $i<10000; $i+=100) {
        $rows=[];
        for ($k=$i+1; $k<=$i+100; $k++) {
            $rows[]=$wpdb->prepare('(%d, %s)', $k, str_repeat('text ',200).($k===9999?'https://stage.example.org/path':''));
        }
        if ($wpdb->query($wpdb->prepare('INSERT INTO %i VALUES ', $table).implode(',',$rows))!==100) throw new RuntimeException('Fixture failed.');
    }
    $p=Profile::parse(['environment'=>'production','hosts'=>'stage.example.org','custom'=>$name.'.body','batch'=>'3','profile'=>'Scale']);
    $start=microtime(true); $queries=$wpdb->num_queries; $max=0; $ticks=0;
    $j=Jobs::start('quick',$p);
    while (in_array($j['status'],['queued','running'],true) && ++$ticks<=100) {
        $then=microtime(true);
        $j=Jobs::tick($j['id']);
        $max=max($max,microtime(true)-$then);
        if ($ticks===5) {
            Jobs::control('pause',$j['id']);
            wp_cache_flush_runtime();
            Jobs::control('resume',$j['id']);
        }
    }
    if ($j['status']!=='completed' || !str_contains(Jobs::report(Store::record($j['id']))->json(),$name.'.body')) throw new RuntimeException('Final-row fixture missed.');
    echo wp_json_encode(['seeded'=>10000,'hit'=>9999,'coverage'=>$j['coverage']['traces'],'ticks'=>$ticks,'elapsed_s'=>round(microtime(true)-$start,3),'max_tick_s'=>round($max,3),'queries'=>$wpdb->num_queries-$queries,'process_peak_mib'=>memory_get_peak_usage(true)/1048576],JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    $wpdb->query($wpdb->prepare('DROP TABLE %i',$table));
}
