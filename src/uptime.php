<?php

    /**
     * libreria del controllo di uptime dei siti
     *
     * Questa libreria contiene le funzioni di glisweb-check-24x7, il controllo di uptime che ha preso il posto di
     * Site24x7 ( 04/11/2026 ) e che dal 05/11/2026 non sta più nel framework glisweb ma vive da solo, installato in
     * /opt/glisweb-check-24x7: un controllo di uptime non deve dipendere da quello che controlla.
     *
     * introduzione
     * ============
     * Ogni server del cluster controlla una volta al minuto tutti i siti glisweb del cluster, i propri e
     * quelli che gli altri server pubblicano, più i siti esterni elencati nella configurazione del cluster, e pubblica a
     * sua volta quello che vede. Di default si controlla ogni host servito, qualunque profilo gli dia il deploy; chi
     * vuole restringere sceglie i profili per cluster, per deploy e per host ( vedi uptimeSiti() ).
     * Un sito è giù quando un server lo trova giù per UPTIME_DEFAULT['soglia'] controlli consecutivi e almeno un altro
     * server lo vede giù: il server che non raggiunge niente ha un problema suo, non del sito. Se nessun altro server
     * risponde, il sito è giù ma non confermato, e l'avviso va solo a noi.
     *
     * Il giro lo fa src/giro.php, lanciato da bin/check, che un timer systemd installato da bin/install esegue ogni
     * minuto; la configurazione del cluster sta in /etc/glisweb/uptime.yaml, quella del singolo sito in
     * etc/uptime/<host>.yaml del suo deploy. Il dettaglio è in docs/MANUALE.md.
     *
     * Le funzioni da uptimeAggiorna() a uptimeDowntime(), più uptimeRegexp(), uptimeProfilo(), uptimeEsterni(),
     * uptimeImpronta() e uptimeRiavvio(), sono pure, e le provano i test di tests/; le altre toccano la rete o il filesystem.
     *
     * costanti
     * ========
     * costante                         | descrizione
     * ---------------------------------|---------------------------------------------------------------
     * UPTIME_DEFAULT                   | i default di un sito, sovrascritti da etc/uptime/<host>.yaml
     * UPTIME_CONFIG                    | la configurazione del cluster
     * UPTIME_DATI                      | la cartella di default dei dati ( vista e registro )
     * UPTIME_RIAVVIO                   | i default di un gruppo di siti esterni da riavviare
     *
     * funzioni
     * ========
     * funzione                         | descrizione
     * ---------------------------------|---------------------------------------------------------------
     * uptimeLeggiConfig()              | legge e completa la configurazione del cluster
     * uptimeVhost()                    | legge gli host HTTPS dei virtual host di Apache e nginx
     * uptimePubblico()                 | dice se un host si risolve nel DNS pubblico verso un IP pubblico
     * uptimeConfig()                   | legge la configurazione di un deploy come la legge il bootstrap glisweb
     * uptimeRegexp()                   | costruisce l'espressione regolare degli host di un sito per uno stato
     * uptimeProfilo()                  | ricava il profilo ( DEV, TEST, PROD... ) che un deploy dà a un host
     * uptimeProfiloAmmesso()           | dice se un profilo è fra quelli da controllare
     * uptimeSiti()                     | raccoglie i siti glisweb da controllare dei deploy del server
     * uptimeEsterni()                  | prepara i siti esterni della configurazione del cluster
     * uptimeImpronta()                 | calcola l'impronta della sezione esterni:, da confrontare fra i server
     * uptimeControlla()                | controlla in parallelo un elenco di siti
     * uptimeVista()                    | legge la vista pubblicata da un altro server
     * uptimeAggiorna()                 | applica l'isteresi agli esiti di un giro
     * uptimeConsenso()                 | decide lo stato di un sito confrontando la vista locale con quelle degli altri
     * uptimeTransizione()              | ricava l'evento del registro dal cambio di stato di un sito
     * uptimeDowntime()                 | genera il DOWNTIME.md di un progetto dal registro
     * uptimeAvvisa()                   | manda un avviso via SMTP diretto
     * uptimeRiavvio()                  | decide cosa fare del riavvio di un gruppo di siti esterni
     * uptimeAzureCredenziali()         | legge le credenziali Azure di un gruppo da riavviare
     * uptimeAzureToken()               | chiede ad Azure il token di un service principal
     * uptimeAzureVm()                  | legge lo stato di una macchina virtuale Azure, o la riavvia
     *
     * dipendenze
     * ==========
     * Servono le estensioni curl e yaml di PHP, e PHPMailer ( composer install ) per uptimeAvvisa(). Non usa niente
     * del framework glisweb: dei deploy legge solo i file di configurazione.
     *
     * licenza
     * =======
     * Questo file fa parte del progetto glisweb-check-24x7 (https://github.com/istricesrl/glisweb-check-24x7) ed è
     * distribuito con la licenza del framework GlisWeb, in LICENSE.md.
     *
     */

    /**
     * i default di un sito
     *
     * percorso     il percorso controllato, se il deploy ha /status/uptime; senza, si controlla la home
     * testo        il testo che la risposta deve contenere ( NULL: nessuno )
     * codice       il codice HTTP atteso ( NULL: qualunque risposta sotto il 500 )
     * timeout      secondi oltre i quali il controllo fallisce
     * lento        secondi oltre i quali la risposta è lenta per soglia giri di fila: va nel registro, non è un
     *              fallimento e non manda mail
     * certificato  giorni di validità residua sotto i quali si avvisa noi
     * soglia       fallimenti consecutivi dopo i quali il sito è giù
     * ritardo      minuti di down confermato dopo i quali si avvisa il referente, se abilitato
     */
    define( 'UPTIME_DEFAULT', array(
        'percorso'      => '/status/uptime',
        'testo'         => 'OK',
        'codice'        => 200,
        'timeout'       => 10,
        'lento'         => 3,
        'certificato'   => 14,
        'soglia'        => 3,
        'ritardo'       => 10
    ) );

    /**
     * la configurazione del cluster, fuori dal repository: contiene token e credenziali SMTP
     */
    define( 'UPTIME_CONFIG', '/etc/glisweb/uptime.yaml' );

    /**
     * la cartella di default di vista e registro, sovrascritta dal campo dati: della configurazione
     */
    define( 'UPTIME_DATI', '/var/lib/glisweb-check-24x7/' );

    /**
     * i default di un gruppo di siti esterni da riavviare, sezione riavvii: della configurazione
     *
     * credenziali          il file json delle credenziali Azure, solo sul server che riavvia ( vedi uptimeAzureCredenziali() )
     * siti                 gli host, fra gli esterni, che devono essere tutti giù perché si riavvii
     * giu_minuti           minuti di down confermato di tutti i siti prima di riavviare
     * max_ogni_minuti      minuti minimi fra due riavvii
     * avviso_dopo_minuti   minuti dopo il riavvio oltre i quali, se è ancora giù, si avvisa noi e il referente
     * secco                true: scrive nel registro riavvierei, senza chiamare Azure e senza mail
     * referente            chi avvisare se il riavvio non basta; senza, i referenti abilitati dei siti
     */
    define( 'UPTIME_RIAVVIO', array(
        'credenziali'           => NULL,
        'siti'                  => array(),
        'giu_minuti'            => 10,
        'max_ogni_minuti'       => 60,
        'avviso_dopo_minuti'    => 15,
        'secco'                 => false,
        'referente'             => array()
    ) );

    /**
     * i default della sezione sms: della configurazione, l'SMS via Skebby quando un riavvio automatico fallisce
     *
     * credenziali          il file json delle credenziali Skebby, fuori dal repository ( vedi uptimeSmsCredenziali() )
     * numeri               i numeri da avvisare, uguali su tutti i server del cluster
     */
    define( 'UPTIME_SMS', array(
        'credenziali'           => NULL,
        'numeri'                => array()
    ) );

    /**
     * legge e completa la configurazione del cluster
     *
     * Completa i campi facoltativi coi default e la cartella dei dati con la barra finale. Il campo deploy:, che
     * serviva quando il controllo stava nel framework, non si usa più e si ignora.
     *
     * @param   string      $file           il file yaml
     *
     * @return  array|null                  la configurazione, NULL se il file manca, non si legge o non ha server:
     *
     */
    function uptimeLeggiConfig( $file = UPTIME_CONFIG ) {

        $conf = ( function_exists( 'yaml_parse_file' ) && is_readable( $file ) ) ? @yaml_parse_file( $file ) : false;

        if( ! is_array( $conf ) || empty( $conf['server'] ) ) {
            return NULL;
        }

        $conf = array_replace( array(
            'cluster'   => array(),
            'token'     => NULL,
            'radice'    => '/var/www/',
            'dati'      => UPTIME_DATI,
            'paralleli' => 4,
            'escludi'   => array(),
            'smtp'      => array(),
            'avvisa'    => array(),
            'esterni'   => array(),
            'riavvii'   => array(),
            'sms'       => array(),
            'profili'   => array( '*' ),
            'assenza'   => 5
        ), $conf );

        $conf['dati'] = rtrim( $conf['dati'], '/' ) . '/';

        return $conf;

    }

    /**
     * legge gli host HTTPS dei virtual host di Apache e nginx
     *
     * Per ogni virtual host in ascolto sulla 443 prende il ServerName ( server_name in nginx, il primo ) e la
     * DocumentRoot ( root ); gli alias restano fuori, perché di solito sono le varianti col www dello stesso sito.
     *
     * @param   array       $cartelle       le cartelle dei virtual host abilitati
     *
     * @return  array                       per document root, senza barra finale, gli host
     *
     */
    function uptimeVhost( $cartelle = array( '/etc/apache2/sites-enabled/', '/etc/nginx/sites-enabled/' ) ) {

        $vhost = array();

        foreach( $cartelle as $cartella ) {
            foreach( (array) glob( rtrim( $cartella, '/' ) . '/*' ) as $file ) {
                $testo = file_get_contents( $file );
                preg_match_all( '/<VirtualHost[^>]*:443>(.*?)<\/VirtualHost>/si', $testo, $apache );
                preg_match_all( '/server\s*\{((?:[^{}]|\{[^{}]*\})*)\}/si', $testo, $nginx );
                foreach( array_merge( $apache[1], $nginx[1] ) as $blocco ) {
                    if( preg_match( '/^\s*(?:ServerName|server_name)\s+([^\s;]+)/mi', $blocco, $n )
                        && preg_match( '/^\s*(?:DocumentRoot|root)\s+"?([^\s";]+)/mi', $blocco, $r )
                        && ( stripos( $blocco, 'ServerName' ) !== false || preg_match( '/listen\s+[^;]*443/i', $blocco ) ) ) {
                        $vhost[ rtrim( $r[1], '/' ) ][] = $n[1];
                    }
                }
            }
        }

        return array_map( 'array_unique', $vhost );

    }

    /**
     * dice se un host si risolve nel DNS pubblico verso un IP pubblico
     *
     * Usa dns_get_record(), che interroga il DNS e non legge /etc/hosts: un vhost di prova puntato a 127.0.0.1 solo
     * su questo server non è un sito che qualcuno visita. Un IP privato o riservato vale come non pubblico.
     *
     * @param   string      $host           il nome, o un IP
     *
     * @return  bool                        true se almeno un indirizzo è pubblico
     *
     */
    function uptimePubblico( $host ) {

        $ip = ( filter_var( $host, FILTER_VALIDATE_IP ) ) ? array( $host ) : array_column( (array) @dns_get_record( $host, DNS_A ), 'ip' );

        foreach( $ip as $i ) {
            if( filter_var( $i, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
                return true;
            }
        }

        return false;

    }

    /**
     * legge la configurazione di un deploy come la legge il bootstrap glisweb
     *
     * Fonde nello stesso ordine di _src/_config.php del framework, dal meno al più importante, i file YAML e poi quelli
     * JSON, prima src/config/ext/ poi src/, prima config.* poi shadow.*. Serve a uptimeProfilo(), che ha bisogno dei
     * siti.
     *
     * @param   string      $dev            la document root del deploy, con la barra finale
     *
     * @return  array                       la configurazione fusa
     *
     */
    function uptimeConfig( $dev ) {

        $config = array();

        foreach( array( 'src/config/ext/config.yaml', 'src/config/ext/shadow.yaml', 'src/config.yaml', 'src/shadow.yaml',
            'src/config/ext/config.json', 'src/config/ext/shadow.json', 'src/config.json', 'src/shadow.json' ) as $file ) {
            if( ! is_readable( $dev . $file ) ) {
                continue;
            }
            if( substr( $file, -5 ) === '.yaml' ) {
                $parte = function_exists( 'yaml_parse_file' ) ? @yaml_parse_file( $dev . $file ) : false;
            } else {
                $parte = json_decode( file_get_contents( $dev . $file ), true );
            }
            if( is_array( $parte ) ) {
                $config = array_replace_recursive( $config, $parte );
            }
        }

        return $config;

    }

    /**
     * costruisce l'espressione regolare degli host di un sito per uno stato
     *
     * È la copia di site2regexp() di _src/_lib/_string.tools.php del framework, la regola con cui _015.site.php
     * riconosce il sito corrente e il suo stato dall'HTTP_HOST. Sta qui copiata, e non inclusa, perché il controllo non
     * deve dipendere da un deploy: se il framework cambia la regola, va cambiata anche qui, e i test di profilo in
     * tests/ vanno aggiornati con lo stesso caso. Mette insieme host e domini dello stato con i loro alias; se fra gli
     * host c'è www, l'host è facoltativo. Il confronto non distingue maiuscole e minuscole, come fa Apache sull'Host.
     *
     * @param   array       $site           un sito della configurazione ( domains, hosts, alias )
     * @param   string      $status         lo stato ( DEV, TEST, PROD... )
     *
     * @return  string|null                 l'espressione regolare, NULL se il sito non ha un dominio per quello stato
     *
     */
    function uptimeRegexp( $site, $status ) {

        // senza dominio lo stato non risponde a nessun host
        if( empty( $site['domains'][ $status ] ) ) {
            return NULL;
        }

        // host dello stato e loro alias
        $hosts = isset( $site['hosts'][ $status ] ) ? array( $site['hosts'][ $status ] ) : array();
        if( isset( $site['alias']['hosts'][ $status ] ) ) {
            $hosts = array_merge( $hosts, (array) $site['alias']['hosts'][ $status ] );
        }

        // dominio dello stato e suoi alias
        $domains = array( $site['domains'][ $status ] );
        if( isset( $site['alias']['domains'][ $status ] ) ) {
            $domains = array_merge( $domains, (array) $site['alias']['domains'][ $status ] );
        }

        // numeratore host in base a www
        $numerator = ( in_array( 'www', $hosts ) ) ? '{0,1}' : '{1}';

        return '/^(?:' . implode( '|', $hosts ) . ')' . $numerator . '(?:\.)*(' . str_replace( '.', '\.', implode( '|', $domains ) ) . '){1}/i';

    }

    /**
     * ricava il profilo ( DEV, TEST, PROD... ) che un deploy dà a un host
     *
     * È la regola con cui _src/_config/_015.site.php del framework decide SITE_STATUS dall'HTTP_HOST: per ogni sito e
     * per ogni stato l'espressione regolare di uptimeRegexp(), e vince la prima che fa match.
     *
     * @param   string      $host           l'host
     * @param   array       $sites          la chiave sites della configurazione del deploy
     *
     * @return  string|null                 il profilo, NULL se nessun sito del deploy risponde a quell'host
     *
     */
    function uptimeProfilo( $host, $sites ) {

        foreach( (array) $sites as $site ) {

            if( empty( $site['domains'] ) || ! is_array( $site['domains'] ) ) {
                continue;
            }

            foreach( array_keys( $site['domains'] ) as $status ) {

                $regex = uptimeRegexp( $site, $status );

                if( $regex !== NULL && preg_match( $regex, $host ) === 1 ) {
                    return $status;
                }

            }

        }

        return NULL;

    }

    /**
     * dice se un profilo è fra quelli da controllare
     *
     * I profili da controllare sono un elenco di modelli alla fnmatch(): PROD* vuol dire PROD, PRODWMS, PRODSITO...,
     * DEV un profilo DEV soltanto, * tutti. Un host a cui nessun sito del deploy risponde vale come DEV, come nel
     * bootstrap glisweb.
     *
     * @param   string|null $profilo        il profilo, di uptimeProfilo()
     * @param   array       $profili        i modelli dei profili da controllare
     *
     * @return  bool                        true se il profilo corrisponde ad almeno un modello
     *
     */
    function uptimeProfiloAmmesso( $profilo, $profili ) {

        foreach( (array) $profili as $modello ) {
            if( fnmatch( (string) $modello, ( $profilo === NULL ) ? 'DEV' : $profilo ) ) {
                return true;
            }
        }

        return false;

    }

    /**
     * raccoglie i siti glisweb da controllare dei deploy del server
     *
     * Un deploy glisweb è una document root <radice>/<progetto>/<cartella> con _src/_config.php, dove la cartella è
     * dev, stable o test: la produzione di solito sta in stable. I suoi siti sono
     * gli host HTTPS che il server web associa a quella document root ( vedi uptimeVhost() ), più i file
     * etc/uptime/<host>.yaml, che sovrascrivono i default del sito con lo stesso host o ne aggiungono uno; un file
     * con attivo: false toglie il sito dal controllo. I siti che non stanno su un server del cluster sono esterni
     * ( vedi uptimeEsterni() ). A parità di host vince il primo deploy in ordine alfabetico, a meno che l'host abbia
     * un file in etc/uptime/ in un altro deploy.
     *
     * Quali host si controllano lo decide il profilo che il deploy gli dà, con la regola di uptimeProfilo(), confrontato
     * coi modelli di uptimeProfiloAmmesso(), su tre livelli, dal più generale al più specifico:
     *
     * livello      dove                                    cosa
     * -------------|---------------------------------------|------------------------------------------------------
     * cluster      profili: di /etc/glisweb/uptime.yaml    i profili da controllare su tutti i deploy, di default *
     * deploy       profili: di etc/uptime.yaml del deploy  sostituisce quelli del cluster per gli host di quel deploy
     * host         attivo: di etc/uptime/<host>.yaml       true lo controlla qualunque sia il profilo, false mai
     *
     * Di default si controlla tutto: si controlla per url, qualunque sia il profilo ( decisione di Fabio del
     * 05/11/2026; il 04/11 erano solo i PROD*, ma un cliente può voler controllare anche DEV e TEST, e un deploy DEV
     * può fare da produzione ). I tre livelli restano per chi vuole restringere. L'elenco escludi: del cluster vince
     * su tutto: è una scelta di chi amministra il server.
     *
     * Restano fuori anche gli host di $escludi e quelli che non si risolvono nel DNS pubblico ( uptimePubblico() ): i
     * vhost di prova solo locali, in /etc/hosts verso 127.0.0.1 col certificato snakeoil, davano un falso down
     * ( due siti sul dev di un progetto, 04/11/2026 ), e gli altri server non li raggiungerebbero.
     *
     * Gli host vengono dai virtual host e non dai domini della configurazione, che decidono solo il profilo: un
     * dominio PROD può stare su un altro server ( il 04/11/2026 il PROD di glisweb era glisweb.it, che web03 non
     * serve ).
     *
     * @param   string      $radice         la cartella dei deploy
     * @param   array       $vhost          gli host per document root, di solito uptimeVhost()
     * @param   array       $escludi        gli host da non controllare
     * @param   array       $scartati       riceve gli host scartati, col motivo: profilo o dns
     * @param   array       $profili        i modelli dei profili da controllare del cluster ( vedi uptimeProfiloAmmesso() )
     *
     * @return  array                       i siti, indicizzati per host, ognuno col suo profilo
     *
     */
    function uptimeSiti( $radice = '/var/www/', $vhost = array(), $escludi = array(), &$scartati = array(), $profili = array( '*' ) ) {

        $siti = array();

        foreach( glob( rtrim( $radice, '/' ) . '/*/*/_src/_config.php' ) as $bootstrap ) {

            $dev = dirname( $bootstrap, 2 ) . '/';

            // un deploy non ancora aggiornato non ha /status/uptime: si controlla la home, che può anche rispondere con un
            // redirect al login o con un 404 se il deploy è un gestionale, quindi senza testo e senza codice atteso
            $base = UPTIME_DEFAULT;
            if( ! file_exists( $dev . '_src/_api/_status/_uptime.php' ) ) {
                $base['percorso'] = '/';
                $base['testo'] = NULL;
                $base['codice'] = NULL;
            }

            // i siti del deploy, per il profilo degli host
            $sites = uptimeConfig( $dev );
            $sites = isset( $sites['sites'] ) ? $sites['sites'] : array();

            // i profili da controllare: quelli del deploy, se li dichiara, altrimenti quelli del cluster
            $deploy = is_readable( $dev . 'etc/uptime.yaml' ) ? (array) @yaml_parse_file( $dev . 'etc/uptime.yaml' ) : array();
            $ammessi = isset( $deploy['profili'] ) ? (array) $deploy['profili'] : $profili;

            // gli host HTTPS che il server web associa al deploy
            $host = array();
            if( isset( $vhost[ rtrim( $dev, '/' ) ] ) ) {
                foreach( $vhost[ rtrim( $dev, '/' ) ] as $h ) {
                    $host[ $h ] = array();
                }
            }

            // i file del deploy sovrascrivono o aggiungono
            $propri = array();
            foreach( glob( $dev . 'etc/uptime/*.yaml' ) as $file ) {
                $h = basename( $file, '.yaml' );
                $host[ $h ] = (array) @yaml_parse_file( $file );
                $propri[ $h ] = true;
            }

            foreach( $host as $h => $override ) {
                if( isset( $siti[ $h ] ) && ( empty( $propri[ $h ] ) || ! empty( $siti[ $h ]['dichiarato'] ) ) ) {
                    continue;
                }
                $sito = array_replace( $base, $override );
                if( ( isset( $sito['attivo'] ) && $sito['attivo'] === false ) || in_array( $h, $escludi ) ) {
                    unset( $siti[ $h ] );
                    continue;
                }
                if( empty( $sito['url'] ) ) {
                    $sito['url'] = 'https://' . $h . $sito['percorso'];
                }
                $profilo = uptimeProfilo( $h, $sites );
                if( ! ( isset( $sito['attivo'] ) && $sito['attivo'] === true ) && ! uptimeProfiloAmmesso( $profilo, $ammessi ) ) {
                    $scartati[ $h ] = 'profilo ' . ( ( $profilo === NULL ) ? 'nessuno' : $profilo );
                    continue;
                }
                if( ! uptimePubblico( parse_url( $sito['url'], PHP_URL_HOST ) ) ) {
                    $scartati[ $h ] = 'dns';
                    continue;
                }
                $sito['deploy'] = $dev;
                $sito['profilo'] = $profilo;
                $sito['dichiarato'] = ! empty( $propri[ $h ] );
                $siti[ $h ] = $sito;
            }

        }

        ksort( $siti );

        return $siti;

    }

    /**
     * prepara i siti esterni della configurazione del cluster
     *
     * I siti esterni sono quelli che non stanno su un server del cluster: li elenca la sezione esterni: di
     * /etc/glisweb/uptime.yaml, uguale su tutti i server, così li controllano tutti e vale il consenso come per gli
     * altri. Non hanno /status/uptime: si guarda la pagina indicata da url:, col codice 200 e, se c'è, il testo
     * atteso. Un sito senza url: si scarta.
     *
     * @param   array       $esterni        la sezione esterni:, indicizzata per host
     *
     * @return  array                       i siti, indicizzati per host, come quelli di uptimeSiti() ma senza deploy
     *
     */
    function uptimeEsterni( $esterni ) {

        $siti = array();

        foreach( (array) $esterni as $h => $sito ) {
            if( empty( $sito['url'] ) ) {
                continue;
            }
            $siti[ $h ] = array_replace( UPTIME_DEFAULT, array( 'testo' => NULL, 'codice' => 200 ), (array) $sito, array( 'deploy' => NULL, 'esterno' => true ) );
        }

        return $siti;

    }

    /**
     * calcola l'impronta della sezione esterni: della configurazione del cluster
     *
     * La sezione deve essere uguale su tutti i server ( vedi uptimeEsterni() ): ognuno pubblica l'impronta della sua
     * nella vista, e il giro la confronta con quella degli altri. Le chiavi si ordinano prima, così l'impronta non
     * cambia se nello yaml cambia solo l'ordine.
     *
     * @param   array       $esterni        la sezione esterni:, indicizzata per host
     *
     * @return  string                      l'impronta, md5 della sezione con le chiavi ordinate
     *
     */
    function uptimeImpronta( $esterni ) {

        $ordina = function( $a ) use( &$ordina ) {
            if( is_array( $a ) ) {
                ksort( $a );
                $a = array_map( $ordina, $a );
            }
            return $a;
        };

        return md5( json_encode( $ordina( (array) $esterni ) ) );

    }

    /**
     * controlla in parallelo un elenco di siti
     *
     * Un controllo riesce se la risposta arriva entro il timeout, col codice atteso e, se il sito ne dichiara uno,
     * col testo atteso; un sito senza codice atteso è su con qualunque risposta sotto il 500. Tempo di risposta e
     * scadenza del certificato si riportano ma non fanno fallire il controllo.
     *
     * I controlli contemporanei sono al massimo $paralleli, e uno nuovo parte appena uno finisce: lanciati tutti
     * insieme, venti siti dello stesso server rispondevano in 8-10 secondi invece che in meno di uno ( 04/11/2026 ).
     *
     * @param   array       $siti           i siti, indicizzati per host ( vedi uptimeSiti() )
     * @param   int         $paralleli      i controlli contemporanei
     *
     * @return  array                       per host: ok, codice, tempo, certificato ( giorni, NULL se ignoto ), errore
     *
     */
    function uptimeControlla( $siti, $paralleli = 4 ) {

        $multi = curl_multi_init();
        $coda = array_keys( $siti );
        $handle = array();
        $risultati = array();
        $esiti = array();

        do {

            // si riempie la finestra
            while( count( $handle ) - count( $risultati ) < $paralleli && ! empty( $coda ) ) {
                $h = array_shift( $coda );
                $handle[ $h ] = curl_init( $siti[ $h ]['url'] );
                curl_setopt_array( $handle[ $h ], array(
                    CURLOPT_RETURNTRANSFER  => true,
                    CURLOPT_FOLLOWLOCATION  => true,
                    CURLOPT_MAXREDIRS       => 3,
                    CURLOPT_CONNECTTIMEOUT  => $siti[ $h ]['timeout'],
                    CURLOPT_TIMEOUT         => $siti[ $h ]['timeout'],
                    CURLOPT_CERTINFO        => true,
                    CURLOPT_USERAGENT       => 'glisweb-check-24x7'
                ) );
                curl_multi_add_handle( $multi, $handle[ $h ] );
            }

            curl_multi_exec( $multi, $attivi );
            if( $attivi ) {
                curl_multi_select( $multi, 1 );
            }

            // in curl_multi l'errore di un trasferimento non arriva da curl_error(), ma da qui
            while( $info = curl_multi_info_read( $multi ) ) {
                $h = array_search( $info['handle'], $handle, true );
                $risultati[ $h ] = $info['result'];
            }

        } while( $attivi || ! empty( $coda ) || count( $risultati ) < count( $handle ) );

        foreach( $handle as $h => $ch ) {

            $corpo = curl_multi_getcontent( $ch );
            $codice = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
            $errore = ( $risultati[ $h ] !== CURLE_OK ) ? curl_strerror( $risultati[ $h ] ) : '';

            // la scadenza è quella del primo certificato della catena, cioè quello del sito
            $certificato = NULL;
            $catena = curl_getinfo( $ch, CURLINFO_CERTINFO );
            if( ! empty( $catena[0]['Expire date'] ) ) {
                $certificato = floor( ( strtotime( $catena[0]['Expire date'] ) - time() ) / 86400 );
            }

            if( empty( $errore ) && ( ( $siti[ $h ]['codice'] === NULL && $codice >= 500 ) || ( $siti[ $h ]['codice'] !== NULL && $codice != $siti[ $h ]['codice'] ) ) ) {
                $errore = 'codice ' . $codice;
            } elseif( empty( $errore ) && ! empty( $siti[ $h ]['testo'] ) && strpos( $corpo, $siti[ $h ]['testo'] ) === false ) {
                $errore = 'testo atteso assente';
            }

            $esiti[ $h ] = array(
                'ok'            => empty( $errore ),
                'codice'        => $codice,
                'tempo'         => round( curl_getinfo( $ch, CURLINFO_TOTAL_TIME ), 2 ),
                'certificato'   => $certificato,
                'errore'        => $errore
            );

            curl_multi_remove_handle( $multi, $ch );
            curl_close( $ch );

        }

        curl_multi_close( $multi );

        return $esiti;

    }

    /**
     * legge la vista pubblicata da un altro server
     *
     * La vista è lo stato.json della cartella dei dati dell'altro server, servito da www/vista.php a chi presenta il
     * token del cluster nell'header X-Glisweb-Uptime.
     *
     * @param   string      $url            l'indirizzo della vista sull'altro server
     * @param   string      $token          il token condiviso del cluster
     * @param   int         $timeout        secondi di attesa
     *
     * @return  array|null                  la vista, NULL se il server non risponde o non la dà
     *
     */
    function uptimeVista( $url, $token, $timeout = 5 ) {

        $ch = curl_init( $url );
        curl_setopt_array( $ch, array(
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_CONNECTTIMEOUT  => $timeout,
            CURLOPT_TIMEOUT         => $timeout,
            CURLOPT_HTTPHEADER      => array( 'X-Glisweb-Uptime: ' . $token ),
            CURLOPT_USERAGENT       => 'glisweb-check-24x7'
        ) );
        $corpo = curl_exec( $ch );
        $codice = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        curl_close( $ch );

        if( $codice != 200 ) {
            return NULL;
        }

        $vista = json_decode( $corpo, true );

        return ( is_array( $vista ) && isset( $vista['siti'] ) ) ? $vista : NULL;

    }

    /**
     * applica l'isteresi agli esiti di un giro
     *
     * Il sito passa giù in locale al fallimento numero $soglia, e torna su al primo controllo riuscito. Allo stesso
     * modo è lento quando risponde oltre $lento secondi per $soglia giri di fila, e smette al primo giro sotto: una
     * prova sola non basta, perché un deploy DEV senza memcache risponde in 6-7 secondi alla prima richiesta a
     * freddo e in due alle successive ( 04/11/2026 ). I siti che non sono fra gli esiti escono dallo stato.
     *
     * @param   array       $stato          lo stato del giro prima, per host
     * @param   array       $esiti          gli esiti di uptimeControlla()
     * @param   int|array   $soglia         i giri consecutivi per dire giù o lento, uno solo o per host
     * @param   int|array   $lento          i secondi oltre i quali la risposta è lenta, uno solo o per host
     *
     * @return  array                       lo stato nuovo, per host: fallimenti, locale ( su|giu ), lenti, lento più l'esito
     *
     */
    function uptimeAggiorna( $stato, $esiti, $soglia = UPTIME_DEFAULT['soglia'], $lento = UPTIME_DEFAULT['lento'] ) {

        $nuovo = array();

        foreach( $esiti as $h => $esito ) {
            $prima = array_replace( array( 'fallimenti' => 0, 'locale' => 'su', 'lenti' => 0 ), isset( $stato[ $h ] ) ? $stato[ $h ] : array() );
            $s = ( is_array( $soglia ) ) ? $soglia[ $h ] : $soglia;
            $l = ( is_array( $lento ) ) ? $lento[ $h ] : $lento;
            $fallimenti = ( $esito['ok'] ) ? 0 : $prima['fallimenti'] + 1;
            $lenti = ( $esito['ok'] && $esito['tempo'] > $l ) ? $prima['lenti'] + 1 : 0;
            $nuovo[ $h ] = array_replace( $prima, $esito, array(
                'fallimenti'    => $fallimenti,
                'locale'        => ( $fallimenti >= $s ) ? 'giu' : 'su',
                'lenti'         => $lenti,
                'lento'         => ( $lenti >= $s )
            ) );
        }

        return $nuovo;

    }

    /**
     * decide lo stato di un sito confrontando la vista locale con quelle degli altri server
     *
     * stato            quando
     * -----------------|------------------------------------------------------------------
     * su               il server lo vede su, o lo vede giù ma un altro server che lo controlla lo vede su
     * giu              il server lo vede giù e almeno un altro server lo vede giù
     * nonconfermato    il server lo vede giù e nessun altro server lo controlla o risponde
     *
     * Avvisa uno solo dei server che lo vedono giù, il primo in ordine alfabetico, perché le mail non arrivino doppie.
     * Un sito nonconfermato non manda mail ( decisione del 06/11/2026 ): va nel registro e nella vista, e se manca il
     * secondo parere perché un server non risponde lo dice una mail sola al giorno, quella dell'assenza ( giro.php ).
     *
     * @param   string      $server         il nome di questo server
     * @param   string      $locale         lo stato locale del sito ( su|giu )
     * @param   array       $viste          per server, lo stato locale che quel server dà al sito; NULL se non risponde
     *                                      o non controlla il sito
     *
     * @return  array                       stato, giu ( i server che lo vedono giù ) e mittente ( true se avvisa questo server )
     *
     */
    function uptimeConsenso( $server, $locale, $viste ) {

        $giu = array();
        $su = 0;

        foreach( $viste as $altro => $vista ) {
            if( $vista === 'giu' ) {
                $giu[] = $altro;
            } elseif( $vista === 'su' ) {
                $su++;
            }
        }

        if( $locale !== 'giu' ) {
            $stato = 'su';
        } elseif( ! empty( $giu ) ) {
            $stato = 'giu';
        } elseif( $su > 0 ) {
            $stato = 'su';
        } else {
            $stato = 'nonconfermato';
        }

        if( $locale === 'giu' ) {
            $giu[] = $server;
        }
        sort( $giu );

        return array(
            'stato'     => $stato,
            'giu'       => $giu,
            'mittente'  => ( $stato !== 'su' && reset( $giu ) === $server )
        );

    }

    /**
     * ricava l'evento del registro dal cambio di stato di un sito
     *
     * Un periodo di down comincia quando il sito passa da su a giu o nonconfermato e finisce quando torna su; se
     * durante il periodo il down viene confermato, la fine lo riporta. Il periodo aperto vive in $sito['dal'].
     *
     * @param   string      $host           il sito
     * @param   array       $sito           lo stato del sito prima del giro ( globale, dal, confermato, errore )
     * @param   string      $stato          lo stato deciso da uptimeConsenso()
     * @param   int         $ora            il timestamp del giro
     * @param   array       $giu            i server che lo vedono giù
     *
     * @return  array                       il sito aggiornato e l'evento ( NULL se non è cambiato niente )
     *
     */
    function uptimeTransizione( $host, $sito, $stato, $ora, $giu = array() ) {

        $prima = isset( $sito['globale'] ) ? $sito['globale'] : 'su';
        $evento = NULL;

        if( $prima === 'su' && $stato !== 'su' ) {
            $sito['dal'] = $ora;
            $sito['confermato'] = ( $stato === 'giu' );
            $evento = array(
                'evento'        => 'inizio',
                'sito'          => $host,
                'ora'           => date( 'c', $ora ),
                'server'        => $giu,
                'confermato'    => $sito['confermato'],
                'errore'        => isset( $sito['errore'] ) ? $sito['errore'] : NULL
            );
        } elseif( $prima !== 'su' && $stato === 'su' ) {
            $evento = array(
                'evento'        => 'fine',
                'sito'          => $host,
                'ora'           => date( 'c', $ora ),
                'inizio'        => date( 'c', $sito['dal'] ),
                'durata'        => $ora - $sito['dal'],
                'confermato'    => ! empty( $sito['confermato'] )
            );
            unset( $sito['dal'], $sito['confermato'], $sito['avvisato'], $sito['referente'] );
        } elseif( $stato === 'giu' ) {
            $sito['confermato'] = true;
        }

        $sito['globale'] = $stato;

        return array( $sito, $evento );

    }

    /**
     * genera il DOWNTIME.md di un progetto dal registro
     *
     * Una riga per periodo di down, dal più recente; un periodo aperto risulta in corso. Il file è generato e non
     * si modifica a mano: il registro, registro.jsonl nella cartella dei dati, è la fonte.
     *
     * @param   array       $eventi         gli eventi del registro, in ordine di scrittura
     * @param   array       $host           i siti del progetto
     *
     * @return  string                      il markdown
     *
     */
    function uptimeDowntime( $eventi, $host ) {

        $periodi = array();
        $aperti = array();

        foreach( $eventi as $e ) {
            if( ! in_array( $e['sito'], $host ) ) {
                continue;
            }
            if( $e['evento'] === 'inizio' ) {
                $aperti[ $e['sito'] ] = count( $periodi );
                $periodi[] = array( 'sito' => $e['sito'], 'inizio' => $e['ora'], 'fine' => NULL, 'durata' => NULL, 'confermato' => $e['confermato'], 'errore' => $e['errore'] );
            } elseif( $e['evento'] === 'fine' && isset( $aperti[ $e['sito'] ] ) ) {
                $i = $aperti[ $e['sito'] ];
                $periodi[ $i ]['fine'] = $e['ora'];
                $periodi[ $i ]['durata'] = $e['durata'];
                $periodi[ $i ]['confermato'] = $e['confermato'];
                unset( $aperti[ $e['sito'] ] );
            }
        }

        $md = '# DOWNTIME' . PHP_EOL . PHP_EOL
            . 'Generato da glisweb-check-24x7 dal suo registro ( registro.jsonl ): non si modifica a mano.' . PHP_EOL
            . 'Un periodo non confermato è stato visto giù da un server solo, mentre gli altri non rispondevano.' . PHP_EOL . PHP_EOL
            . '| inizio | fine | durata | sito | confermato | motivo |' . PHP_EOL
            . '|---|---|---|---|---|---|' . PHP_EOL;

        foreach( array_reverse( $periodi ) as $p ) {
            $md .= '| ' . date( 'Y-m-d H:i', strtotime( $p['inizio'] ) )
                . ' | ' . ( ( $p['fine'] === NULL ) ? 'in corso' : date( 'Y-m-d H:i', strtotime( $p['fine'] ) ) )
                . ' | ' . ( ( $p['durata'] === NULL ) ? '' : ceil( $p['durata'] / 60 ) . ' min' )
                . ' | ' . $p['sito']
                . ' | ' . ( ( $p['confermato'] ) ? 'sì' : 'no' )
                . ' | ' . str_replace( '|', '/', (string) $p['errore'] )
                . ' |' . PHP_EOL;
        }

        return $md;

    }

    /**
     * una durata in secondi detta a parole: minuti, oppure ore e minuti
     *
     * @param   int         $secondi        la durata
     * @return  string                      p.es. "7 minuti", "2 ore e 5 minuti"
     */
    function uptimeDurata( $secondi ) {

        $m = max( 1, (int) ceil( $secondi / 60 ) );
        if( $m < 60 ) {
            return $m . ( ( $m === 1 ) ? ' minuto' : ' minuti' );
        }
        $h = intdiv( $m, 60 );
        $m = $m % 60;
        return $h . ( ( $h === 1 ) ? ' ora' : ' ore' ) . ( ( $m === 0 ) ? '' : ' e ' . $m . ( ( $m === 1 ) ? ' minuto' : ' minuti' ) );

    }

    /**
     * manda un avviso via SMTP diretto
     *
     * Non passa da nessuna coda: quella delle mail di un sito vive nel suo database, proprio quello che potrebbe
     * essere giù. Con la porta 587 usa STARTTLS, con la 465 TLS implicito, come sendMail() del framework.
     *
     * @param   array       $smtp           host, port, user, pasw, from della sezione smtp della configurazione
     * @param   array       $a              gli indirizzi
     * @param   string      $oggetto        l'oggetto
     * @param   string      $corpo          il corpo, in testo semplice
     * @param   string      $errore         riceve il motivo, se l'invio non riesce
     *
     * @return  bool                        l'esito dell'invio
     *
     */
    function uptimeAvvisa( $smtp, $a, $oggetto, $corpo, &$errore = NULL ) {

        if( empty( $a ) ) {
            $errore = 'nessun destinatario';
            return false;
        }

        if( ! class_exists( 'PHPMailer\PHPMailer\PHPMailer' ) ) {
            $errore = 'PHPMailer assente, manca composer install';
            return false;
        }

        $mail = new PHPMailer\PHPMailer\PHPMailer( true );

        try {

            $mail->isSMTP();
            $mail->Host = isset( $smtp['host'] ) ? $smtp['host'] : 'localhost';
            $mail->Port = isset( $smtp['port'] ) ? $smtp['port'] : 25;
            $mail->Timeout = 15;

            if( ! empty( $smtp['user'] ) ) {
                $mail->SMTPAuth = true;
                $mail->Username = $smtp['user'];
                $mail->Password = isset( $smtp['pasw'] ) ? $smtp['pasw'] : '';
            }

            if( $mail->Port == 587 ) {
                $mail->SMTPSecure = 'tls';
            } elseif( $mail->Port == 465 ) {
                $mail->SMTPSecure = 'ssl';
            }

            $mail->CharSet = 'UTF-8';
            $mail->setFrom( $smtp['from'], 'glisweb-check-24x7' );
            foreach( (array) $a as $indirizzo ) {
                $mail->addAddress( $indirizzo );
            }
            $mail->Subject = $oggetto;
            $mail->isHTML( false );
            $mail->Body = $corpo;

            return $mail->send();

        } catch( Exception $e ) {

            $errore = $mail->ErrorInfo;
            return false;

        }

    }

    /**
     * decide cosa fare del riavvio di un gruppo di siti esterni che stanno sulla stessa macchina
     *
     * Il gruppo scatta solo se tutti i suoi siti sono giù confermati ( globale 'giu' ) da giu_minuti minuti di fila,
     * contati dal primo giro in cui lo sono tutti; dopo un riavvio non se ne fa un altro nello stesso periodo di down,
     * che si chiude solo quando i siti tornano tutti su, e comunque non prima di max_ogni_minuti dal precedente. Se
     * avviso_dopo_minuti dopo il riavvio i siti non sono ancora tutti su, si avvisa una volta sola, senza ritentare.
     *
     * Lo stato del gruppo ha giu_dal ( il primo giro coi siti tutti giù ), riavviato ( il riavvio del periodo in
     * corso ), ultimo ( l'ultimo riavvio, che regola il massimo ) e avvisato ( l'avviso del periodo è partito ).
     *
     * @param   array       $gruppo         il gruppo, completato coi default di UPTIME_RIAVVIO
     * @param   array       $stato          lo stato del gruppo al giro precedente, vuoto al primo
     * @param   array       $vista          la vista di questo giro, dopo il consenso
     * @param   int         $ora            il timestamp del giro
     *
     * @return  array                       lo stato nuovo, e l'azione: 'riavvia', 'ancora-giu', 'risolto' o NULL
     *
     */
    function uptimeRiavvio( $gruppo, $stato, $vista, $ora ) {

        $stato = array_replace( array( 'giu_dal' => NULL, 'riavviato' => NULL, 'ultimo' => NULL, 'avvisato' => false ), (array) $stato );
        $azione = NULL;

        // tutti giù confermati, o tutti su; un sito che non è nella vista non è né l'uno né l'altro
        $giu = $su = ! empty( $gruppo['siti'] );
        foreach( (array) $gruppo['siti'] as $h ) {
            $g = isset( $vista[ $h ]['globale'] ) ? $vista[ $h ]['globale'] : NULL;
            $giu = $giu && ( $g === 'giu' );
            $su = $su && ( $g === 'su' );
        }

        $stato['giu_dal'] = $giu ? ( ( $stato['giu_dal'] === NULL ) ? $ora : $stato['giu_dal'] ) : NULL;

        if( $stato['riavviato'] !== NULL ) {
            if( $su ) {
                $azione = 'risolto';
                $stato['riavviato'] = NULL;
                $stato['avvisato'] = false;
            } elseif( ! $stato['avvisato'] && $ora - $stato['riavviato'] >= $gruppo['avviso_dopo_minuti'] * 60 ) {
                $azione = 'ancora-giu';
                $stato['avvisato'] = true;
            }
        } elseif( $giu && $ora - $stato['giu_dal'] >= $gruppo['giu_minuti'] * 60
            && ( $stato['ultimo'] === NULL || $ora - $stato['ultimo'] >= $gruppo['max_ogni_minuti'] * 60 ) ) {
            $azione = 'riavvia';
            $stato['riavviato'] = $stato['ultimo'] = $ora;
            $stato['avvisato'] = false;
        }

        return array( $stato, $azione );

    }

    /**
     * legge le credenziali Azure di un gruppo da riavviare
     *
     * Il file sta solo sul server che deve riavviare, fuori dal repository, root:root 600: un server che non lo legge
     * non riavvia, e così su un cluster la macchina la riavvia un server solo. Oltre alle chiavi obbligatorie può
     * avere login e management, gli indirizzi di base delle API, che servono solo ai test per puntare a un Azure finto.
     *
     * @param   string      $file           il file json delle credenziali
     *
     * @return  array|null                  le credenziali, NULL se il file non si legge o manca una chiave
     *
     */
    function uptimeAzureCredenziali( $file ) {

        $c = ( ! empty( $file ) && is_readable( $file ) ) ? json_decode( file_get_contents( $file ), true ) : NULL;

        if( ! is_array( $c ) ) {
            return NULL;
        }

        foreach( array( 'tenant', 'client_id', 'client_secret', 'subscription', 'resource_group', 'vm' ) as $k ) {
            if( empty( $c[ $k ] ) ) {
                return NULL;
            }
        }

        return array_replace( array(
            'login'         => 'https://login.microsoftonline.com',
            'management'    => 'https://management.azure.com'
        ), $c );

    }

    /**
     * chiede ad Azure il token di un service principal, col flusso client_credentials
     *
     * @param   array       $c              le credenziali, da uptimeAzureCredenziali()
     * @param   string      $errore         riceve il motivo, se il token non arriva; non contiene mai il segreto
     *
     * @return  string|null                 il token, NULL se non arriva
     *
     */
    function uptimeAzureToken( $c, &$errore = NULL ) {

        $ch = curl_init( rtrim( $c['login'], '/' ) . '/' . rawurlencode( $c['tenant'] ) . '/oauth2/v2.0/token' );
        curl_setopt_array( $ch, array(
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_TIMEOUT         => 20,
            CURLOPT_POST            => true,
            CURLOPT_POSTFIELDS      => http_build_query( array(
                'grant_type'        => 'client_credentials',
                'client_id'         => $c['client_id'],
                'client_secret'     => $c['client_secret'],
                'scope'             => 'https://management.azure.com/.default'
            ) )
        ) );
        $r = json_decode( (string) curl_exec( $ch ), true );
        $codice = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $errore = curl_error( $ch );
        curl_close( $ch );

        if( $codice == 200 && ! empty( $r['access_token'] ) ) {
            $errore = NULL;
            return $r['access_token'];
        }

        // NOTA si riporta il codice d'errore di Azure e non la risposta intera, che non si sa cosa contenga
        $errore = 'token: ' . ( $codice ? 'codice ' . $codice : $errore ) . ( isset( $r['error'] ) ? ' ' . $r['error'] : '' );
        return NULL;

    }

    /**
     * legge lo stato di una macchina virtuale Azure, o la riavvia
     *
     * Lo stato è quello di instanceView, p.es. PowerState/running; il riavvio è asincrono, e Azure lo accetta con 202.
     *
     * @param   array       $c              le credenziali, da uptimeAzureCredenziali()
     * @param   string      $token          il token, da uptimeAzureToken()
     * @param   string      $azione         'stato' o 'riavvia'
     * @param   string      $errore         riceve il motivo, se la chiamata non riesce
     *
     * @return  string|int|null             per 'stato' lo stato, per 'riavvia' il codice HTTP, NULL se non riesce
     *
     */
    function uptimeAzureVm( $c, $token, $azione, &$errore = NULL ) {

        $url = rtrim( $c['management'], '/' ) . '/subscriptions/' . rawurlencode( $c['subscription'] )
            . '/resourceGroups/' . rawurlencode( $c['resource_group'] ) . '/providers/Microsoft.Compute/virtualMachines/'
            . rawurlencode( $c['vm'] ) . ( ( $azione === 'riavvia' ) ? '/restart' : '/instanceView' ) . '?api-version=2023-03-01';

        $ch = curl_init( $url );
        curl_setopt_array( $ch, array(
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_TIMEOUT         => 30,
            CURLOPT_HTTPHEADER      => array( 'Authorization: Bearer ' . $token )
        ) );
        if( $azione === 'riavvia' ) {
            curl_setopt( $ch, CURLOPT_POST, true );
            curl_setopt( $ch, CURLOPT_POSTFIELDS, '' );
        }
        $r = json_decode( (string) curl_exec( $ch ), true );
        $codice = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $errore = curl_error( $ch );
        curl_close( $ch );

        if( $azione === 'riavvia' ) {
            $errore = ( $codice == 202 ) ? NULL : 'riavvio: ' . ( $codice ? 'codice ' . $codice : $errore );
            return $codice ? $codice : NULL;
        }

        if( $codice == 200 && isset( $r['statuses'] ) ) {
            $errore = NULL;
            $stati = array();
            foreach( $r['statuses'] as $s ) {
                $stati[] = $s['code'];
            }
            $potenza = preg_grep( '/^PowerState\//', $stati );
            return empty( $potenza ) ? implode( ', ', $stati ) : reset( $potenza );
        }

        $errore = 'stato: ' . ( $codice ? 'codice ' . $codice : $errore );
        return NULL;

    }

    /**
     * legge le credenziali Skebby per gli SMS
     *
     * Il file sta fuori dal repository, root:root 600, e lo yaml ne dice solo il percorso: un server che non lo legge
     * non manda SMS, e quelli che nascono lì li manda un altro server del cluster ( vedi uptimeSmsMittente() ). Oltre
     * a username e password può avere url, l'indirizzo di base dell'API, che serve ai test per puntare a uno Skebby
     * finto, e message_type, il tipo di messaggio; la chiave type, se c'è, è quella del framework e non si usa.
     *
     * @param   string      $file           il file json delle credenziali
     *
     * @return  array|null                  le credenziali, NULL se il file non si legge o manca una chiave
     *
     */
    function uptimeSmsCredenziali( $file ) {

        $c = ( ! empty( $file ) && is_readable( $file ) ) ? json_decode( file_get_contents( $file ), true ) : NULL;

        if( ! is_array( $c ) || empty( $c['username'] ) || empty( $c['password'] ) ) {
            return NULL;
        }

        return array_replace( array(
            'url'           => 'https://api.skebby.it/API/v1.0/REST/',
            'message_type'  => 'TI'
        ), $c );

    }

    /**
     * porta un numero di telefono nel formato internazionale che vuole Skebby, p.es. +393330000000
     *
     * @param   string      $numero         il numero, con o senza prefisso, spazi e trattini
     *
     * @return  string                      il numero col + e il prefisso internazionale, +39 se non ce l'ha
     *
     */
    function uptimeSmsNumero( $numero ) {

        $n = preg_replace( '/[^0-9+]/', '', (string) $numero );

        if( substr( $n, 0, 2 ) === '00' ) {
            return '+' . substr( $n, 2 );
        }

        return ( substr( $n, 0, 1 ) === '+' ) ? $n : '+39' . $n;

    }

    /**
     * manda un SMS via l'API REST di Skebby: login, poi invio
     *
     * Il login è in HTTP Basic e risponde user_key;session_key, che l'invio vuole negli header. Lo user-agent va
     * esplicito: Skebby risponde 403 a quello di default di alcuni client ( 02/12/2026 ).
     *
     * @param   array       $c              le credenziali, da uptimeSmsCredenziali()
     * @param   array       $numeri         i numeri, normalizzati con uptimeSmsNumero()
     * @param   string      $testo          il testo del messaggio
     * @param   string      $errore         riceve il motivo, se l'invio non riesce; non contiene mai la password
     *
     * @return  bool                        true se Skebby ha accettato il messaggio
     *
     */
    function uptimeSms( $c, $numeri, $testo, &$errore = NULL ) {

        $base = rtrim( $c['url'], '/' ) . '/';

        $ch = curl_init( $base . 'login' );
        curl_setopt_array( $ch, array(
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_TIMEOUT         => 20,
            CURLOPT_USERPWD         => $c['username'] . ':' . $c['password'],
            CURLOPT_USERAGENT       => 'glisweb-check-24x7'
        ) );
        $chiavi = explode( ';', trim( (string) curl_exec( $ch ) ) );
        $codice = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $errore = curl_error( $ch );
        curl_close( $ch );

        if( $codice != 200 || count( $chiavi ) < 2 ) {
            $errore = 'sms login: ' . ( $codice ? 'codice ' . $codice : $errore );
            return false;
        }

        $ch = curl_init( $base . 'sms' );
        curl_setopt_array( $ch, array(
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_TIMEOUT         => 20,
            CURLOPT_USERAGENT       => 'glisweb-check-24x7',
            CURLOPT_POST            => true,
            CURLOPT_POSTFIELDS      => json_encode( array(
                'returnCredits'     => false,
                'recipient'         => array_values( array_map( 'uptimeSmsNumero', (array) $numeri ) ),
                'message'           => $testo,
                'message_type'      => $c['message_type']
            ) ),
            CURLOPT_HTTPHEADER      => array( 'Content-type: application/json', 'user_key: ' . $chiavi[0], 'Session_key: ' . $chiavi[1] )
        ) );
        $r = json_decode( (string) curl_exec( $ch ), true );
        $codice = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $errore = curl_error( $ch );
        curl_close( $ch );

        if( ( $codice == 200 || $codice == 201 ) && isset( $r['result'] ) && $r['result'] === 'OK' ) {
            $errore = NULL;
            return true;
        }

        $errore = 'sms invio: ' . ( $codice ? 'codice ' . $codice : $errore ) . ( isset( $r['result'] ) ? ' ' . $r['result'] : '' );
        return false;

    }

    /**
     * sceglie il server del cluster che manda gli SMS nati su un server senza credenziali Skebby
     *
     * È il primo in ordine alfabetico fra quelli che le hanno e che danno la vista, così l'SMS parte una volta sola;
     * se quello sparisce, tocca al successivo.
     *
     * @param   string      $io             il nome di questo server
     * @param   bool        $puo            se questo server ha le credenziali e i numeri
     * @param   array       $altri          le viste degli altri server, NULL per chi non l'ha data
     *
     * @return  string|null                 il nome del server, NULL se nessuno può
     *
     */
    function uptimeSmsMittente( $io, $puo, $altri ) {

        $nomi = $puo ? array( $io ) : array();

        foreach( $altri as $nome => $a ) {
            if( $a !== NULL && ! empty( $a['sms']['puo'] ) ) {
                $nomi[] = $nome;
            }
        }

        sort( $nomi );

        return empty( $nomi ) ? NULL : $nomi[0];

    }
