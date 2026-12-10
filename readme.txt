=== Healthcheck Controle Online ===
Contributors: controleonline
Tags: healthcheck, monitoring, uptime
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.1.0
License: MIT

Healthcheck no contrato do healthcheck-sdk da Controle Online e auto-registro nos monitores.

== Description ==

Endpoint GET /wp-json/controleonline/v1/health (200 ok, 503 com o banco fora) e registro automático nos
monitores configurados em Configurações > Healthcheck. Documentação: https://github.com/ControleOnline/healthcheck-wordpress/wiki

O /health também traz as métricas do servidor (contrato 1.1): disco (uso e I/O), memória, CPU, uptime e
tamanho dos logs configurados em wp-content/healthcheck.json (ou na constante COHC_CONFIG_FILE). A coleta roda
pelo WP-Cron no máximo uma vez por minuto e fica num arquivo. O endpoint só lê esse arquivo e informa
collected_at.

== Changelog ==

= 1.1.0 =
* Métricas do servidor do contrato 1.1: host, memória, CPU (uso e iowait), disco (I/O) e logs, coletadas
  pelo WP-Cron em um snapshot (nunca por requisição), com collected_at e collected_age_seconds.
* Arquivo healthcheck.json para escolher o disco e os logs monitorados.

= 1.0.0 =
* Healthcheck no contrato do healthcheck-sdk e auto-registro nos monitores.
