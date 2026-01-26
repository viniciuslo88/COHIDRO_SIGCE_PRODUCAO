<?php
// /php/sso_config.php

// CHAVE FORTE (>= 64 chars). Use a MESMA em todos os subdomínios (aai/sigce/sigcc).
define('SSO_SECRET', '7c0a84a0bbd12b745e90bb3a9ebc5c760adc0ea93115e7ac2b39ff7912ade9585b9bed00aabf143136571bf74983e359790dcdc3ac679eaee66b899b3f6bc3f9');

define('SSO_COOKIE_NAME', 'coh_sso');
define('SSO_COOKIE_DOMAIN', '.gerenciamentocohidro.com.br');

// 8 horas
define('SSO_TTL_SECONDS', 8 * 3600);

// issuer
define('SSO_ISSUER', 'gerenciamentocohidro');
