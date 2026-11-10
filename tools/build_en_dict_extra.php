<?php
// Builds public_html/assets/i18n/en-dict-extra.js (browser twin of app/Lang/auto_en_new_screens.php).
// Run after editing the PHP file: php tools/build_en_dict_extra.php
$root = dirname(__DIR__);
$map = require $root . '/app/Lang/auto_en_new_screens.php';
$json = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$js = "(function(d,x){for(var k in x)if(!Object.prototype.hasOwnProperty.call(d,k))d[k]=x[k];})(window.TF_EN_DICT=window.TF_EN_DICT||{}," . $json . ");\n";
file_put_contents($root . '/public_html/assets/i18n/en-dict-extra.js', $js);
echo 'wrote ' . count($map) . " entries\n";
