<?php

    /**
     * router del server PHP integrato usato dai test d'integrazione
     *
     * /glisweb-check-24x7/vista.php    la vista vera, www/vista.php, con la configurazione di GLISWEB_CHECK_CONFIG
     * /ok                              un sito su, che risponde OK
     * /lento                           un sito su che risponde OK dopo un secondo e mezzo
     * /altro                           la vista finta di un altro server, il file di TEST_ALTRO
     * /azure-login/<tenant>/...        il token di un Azure finto, solo col segreto segreto-di-prova
     * /azure/.../instanceView          lo stato della macchina dell'Azure finto, PowerState/running
     * /azure/.../restart               il riavvio dell'Azure finto: 202, e una riga nel file di TEST_AZURE
     * /skebby/login                     il login di uno Skebby finto, solo con utente-di-prova:password-di-prova e uno user-agent
     * /skebby/sms                      l'invio dello Skebby finto: 201, e la richiesta in una riga del file di TEST_SMS
     * tutto il resto                   404
     *
     */

    $percorso = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );

    if( $percorso === '/glisweb-check-24x7/vista.php' ) {
        require dirname( __DIR__, 2 ) . '/www/vista.php';
    } elseif( $percorso === '/ok' ) {
        echo 'OK';
    } elseif( $percorso === '/lento' ) {
        usleep( 1500000 );
        echo 'OK';
    } elseif( $percorso === '/altro' && getenv( 'TEST_ALTRO' ) && is_readable( getenv( 'TEST_ALTRO' ) ) ) {
        header( 'Content-type: application/json' );
        readfile( getenv( 'TEST_ALTRO' ) );
    } elseif( preg_match( '#^/azure-login/[^/]+/oauth2/v2\.0/token$#', $percorso ) && $_SERVER['REQUEST_METHOD'] === 'POST' ) {
        header( 'Content-type: application/json' );
        if( isset( $_POST['client_secret'], $_POST['grant_type'] ) && $_POST['client_secret'] === 'segreto-di-prova' && $_POST['grant_type'] === 'client_credentials' ) {
            echo json_encode( array( 'access_token' => 'token-azure-di-prova', 'token_type' => 'Bearer' ) );
        } else {
            http_response_code( 401 );
            echo json_encode( array( 'error' => 'invalid_client' ) );
        }
    } elseif( preg_match( '#^/azure/subscriptions/[^/]+/resourceGroups/[^/]+/providers/Microsoft\.Compute/virtualMachines/[^/]+/(instanceView|restart)$#', $percorso, $m ) ) {
        header( 'Content-type: application/json' );
        if( ! isset( $_SERVER['HTTP_AUTHORIZATION'] ) || $_SERVER['HTTP_AUTHORIZATION'] !== 'Bearer token-azure-di-prova' ) {
            http_response_code( 401 );
            echo json_encode( array( 'error' => array( 'code' => 'InvalidAuthenticationToken' ) ) );
        } elseif( $m[1] === 'restart' && $_SERVER['REQUEST_METHOD'] === 'POST' ) {
            file_put_contents( getenv( 'TEST_AZURE' ), 'restart' . PHP_EOL, FILE_APPEND );
            http_response_code( 202 );
        } else {
            echo json_encode( array( 'statuses' => array( array( 'code' => 'ProvisioningState/succeeded' ), array( 'code' => 'PowerState/running' ) ) ) );
        }
    } elseif( $percorso === '/skebby/login' ) {
        $utente = isset( $_SERVER['PHP_AUTH_USER'] ) ? $_SERVER['PHP_AUTH_USER'] . ':' . $_SERVER['PHP_AUTH_PW'] : NULL;
        if( $utente === 'utente-di-prova:password-di-prova' && ! empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
            echo 'chiave-utente;chiave-sessione';
        } else {
            http_response_code( 401 );
        }
    } elseif( $percorso === '/skebby/sms' && $_SERVER['REQUEST_METHOD'] === 'POST' ) {
        header( 'Content-type: application/json' );
        if( isset( $_SERVER['HTTP_USER_KEY'], $_SERVER['HTTP_SESSION_KEY'] ) && $_SERVER['HTTP_USER_KEY'] === 'chiave-utente' && $_SERVER['HTTP_SESSION_KEY'] === 'chiave-sessione' ) {
            file_put_contents( getenv( 'TEST_SMS' ), json_encode( json_decode( file_get_contents( 'php://input' ), true ) ) . PHP_EOL, FILE_APPEND );
            http_response_code( 201 );
            echo json_encode( array( 'result' => 'OK', 'order_id' => 'ordine-di-prova' ) );
        } else {
            http_response_code( 401 );
        }
    } else {
        http_response_code( 404 );
        echo 'non trovato';
    }
