<?php
use Ideia\Companies;
use Ideia\Crypto;
use Ideia\Ledger;

return [
    'encripta e desencripta; palavra-passe errada ou ficheiro alterado são recusados' => function () {
        $plain = "SQLite format 3\0" . random_bytes(5000);
        $enc = Crypto::encrypt($plain, 'segredo-forte', 20000);
        check(Crypto::isEncrypted($enc), 'começa pela assinatura');
        check(!str_contains($enc, 'SQLite format 3'), 'conteúdo não fica legível');
        same($plain, Crypto::decrypt($enc, 'segredo-forte'));
        throws(fn() => Crypto::decrypt($enc, 'segredo-errado'), 'Palavra-passe errada');
        $tampered = $enc;
        $tampered[strlen($tampered) - 10] = chr(ord($tampered[strlen($tampered) - 10]) ^ 1);
        throws(fn() => Crypto::decrypt($tampered, 'segredo-forte'), 'alterado');
        $header = $enc;
        $header[20] = chr(ord($header[20]) ^ 1); // sal alterado: o cabeçalho é autenticado
        throws(fn() => Crypto::decrypt($header, 'segredo-forte'), 'Palavra-passe errada');
        throws(fn() => Crypto::encrypt($plain, 'curta'), '8 caracteres');
        throws(fn() => Crypto::decrypt('SQLite format 3', 'segredo-forte'), 'não é uma cópia encriptada');
        check(Crypto::encrypt($plain, 'segredo-forte', 20000) !== $enc, 'sal e IV aleatórios em cada cópia');
    },
    'cópia encriptada da empresa é restaurada só com a palavra-passe certa' => function () {
        $db = demoCompany('Cofre');
        $id = basename($db->path, '.ideia');
        $before = Ledger::verifyChain($db);
        $autosBefore = (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'copia.seguranca'");
        [$content, $name] = Companies::encryptedBackup($id, 'palavra-passe-1');
        check(str_ends_with($name, '_encriptada.ideia'));
        check(Crypto::isEncrypted($content));
        // não conta como cópia de segurança local (a cópia automática diária continua a funcionar)
        same($autosBefore, (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'copia.seguranca'"));
        same(1, (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'copia.encriptada'"));
        $tmp = tempnam(sys_get_temp_dir(), 'enc');
        file_put_contents($tmp, $content);
        throws(fn() => Companies::restore($tmp, $name), 'está encriptada');
        throws(fn() => Companies::restore($tmp, $name, 'errada-123'), 'Palavra-passe errada');
        $r = Companies::restore($tmp, $name, 'palavra-passe-1');
        @unlink($tmp);
        check($r['id'] !== $id, 'entra como empresa nova, sem substituir');
        $copy = Companies::open($r['id']);
        check(str_starts_with((string) $copy->meta('company_name'), $db->meta('company_name') . ' (cópia de '), 'mesmo nome e NIF: a cópia fica com a data no nome');
        same($before['count'], Ledger::verifyChain($copy)['count']);
        check(Ledger::verifyChain($copy)['ok']);
        throws(fn() => Companies::encryptedBackup($id, '1234'), '8 caracteres');
    },
];
