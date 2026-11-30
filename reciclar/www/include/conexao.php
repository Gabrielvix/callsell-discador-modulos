<?php

/**
 * Conexão PDO com call_center.
 * Credenciais lidas de /etc/issabel.conf (mysqlrootpwd) — acompanha troca de senha.
 */
class Banco
{
    private static $dbNome = 'call_center';
    private static $dbHost = 'localhost';
    private static $dbUsuario = 'root';
    private static $cont = null;
    private static $credsLoaded = false;
    private static $dbSenha = '';

    public function __construct()
    {
        die('Erro: Init não permitido.');
    }

    /**
     * Lê mysqlrootpwd de /etc/issabel.conf (formato chave=valor).
     */
    private static function carregarCredenciais()
    {
        if (self::$credsLoaded) {
            return;
        }
        self::$credsLoaded = true;

        $confFile = '/etc/issabel.conf';
        if (!is_readable($confFile)) {
            die('Não foi possível ler /etc/issabel.conf');
        }

        $senha = null;
        $fh = fopen($confFile, 'r');
        if ($fh === false) {
            die('Não foi possível abrir /etc/issabel.conf');
        }
        while (($line = fgets($fh)) !== false) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            if (stripos($line, 'mysqlrootpwd') !== 0) {
                continue;
            }
            $parts = explode('=', $line, 2);
            if (count($parts) === 2) {
                $senha = trim($parts[1]);
            }
            break;
        }
        fclose($fh);

        if ($senha === null || $senha === '') {
            die('mysqlrootpwd não encontrado em /etc/issabel.conf');
        }
        self::$dbSenha = $senha;
    }

    public static function conectar()
    {
        if (self::$cont !== null) {
            return self::$cont;
        }

        self::carregarCredenciais();

        try {
            self::$cont = new PDO(
                'mysql:host='.self::$dbHost.';dbname='.self::$dbNome.';charset=utf8mb4',
                self::$dbUsuario,
                self::$dbSenha,
                array(
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                )
            );
        } catch (PDOException $exception) {
            die('Falha na conexão com o banco: '.$exception->getMessage());
        }

        return self::$cont;
    }

    /**
     * DSN PEAR/paloDB com senha URL-encoded (suporta .@=_!-).
     */
    public static function dsnPalo()
    {
        self::carregarCredenciais();
        return 'mysql://'
            .rawurlencode(self::$dbUsuario).':'
            .rawurlencode(self::$dbSenha).'@'
            .self::$dbHost.'/'
            .self::$dbNome;
    }

    public static function desconectar()
    {
        self::$cont = null;
    }
}
