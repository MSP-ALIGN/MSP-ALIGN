<?php
declare(strict_types=1);

/**
 * 2.58.0 Simpler documents:
 *  - client_required_documents: the document that counts as one of a client's required ones, when it wasn't made from Align's
 *    template (Docs\Related::status), e.g. the client's own signed PDF.
 *  - documents.no_sign: this one doesn't need a signature, so its page stops offering it.
 *  - doc_sign_signers.last_call_at: when a signer got the last reminder before their link runs out.
 *  - The built-in templates take their effective date and version when the document is published (Docs\Stamp). Same rule as
 *    101 and 105: a built-in template is updated only while its body is still exactly the one before (matched by SHA-256),
 *    so a template an MSP edited is left alone, and documents already made from a template never change.
 * Safe to run again: everything is checked first, and nothing is deleted.
 */
return function (): void {
    $db = Align\DB::pdo();
    $col = fn(string $t, string $c) => (bool) Align\DB::value('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]);
    $db->exec('CREATE TABLE IF NOT EXISTS client_required_documents (
        client_id INT UNSIGNED NOT NULL,
        template_id INT UNSIGNED NOT NULL,
        document_id INT UNSIGNED NOT NULL,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (client_id, template_id),
        KEY idx_crd_document (document_id),
        CONSTRAINT fk_crd_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
        CONSTRAINT fk_crd_template FOREIGN KEY (template_id) REFERENCES document_templates(id) ON DELETE CASCADE,
        CONSTRAINT fk_crd_document FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    if (!$col('documents', 'no_sign')) {
        $db->exec('ALTER TABLE documents ADD COLUMN no_sign TINYINT(1) NOT NULL DEFAULT 0 AFTER portal_shared');
    }
    if (!$col('doc_sign_signers', 'last_call_at')) {
        $db->exec('ALTER TABLE doc_sign_signers ADD COLUMN last_call_at DATETIME NULL AFTER token_expires_at');
    }
    // slug => SHA-256 of the built-in body it replaces
    $replace = [
        'acceptable-use' => 'a528acb55921d72f31d7cbd9ce947d791ae44ea068736916300576cc6da1dd35',
        'access-control-policy' => '0e856ff0e7f98e1e29882f7078d9de73e5c958da2f070a0ae794d2642024e4fb',
        'asset-management-policy' => '4e2084c87a0457898131badb04b1ed07f1a5f50480e5001c16f172967ff8adae',
        'backup-recovery-policy' => '4faa6edd729ca9652ce8110db056613bf11b402f866064b8211037a7357f4c01',
        'bcdr-plan' => 'f56fa51f85bc5519e7894cb2c9f38bb1bbb54275cbb532f876bb9bec2808448f',
        'change-management-policy' => '7d98c148436f703b631d9ae99a3cbe250a2818cad662cfee0ac267684d33f7c0',
        'client-built-software-policy' => 'd7578081040f3b6ac1e6558851c4486ae9c73074e63552c9cf780fbb50b1e277',
        'cmmc-l1-affirmation' => '9c4547fa9ef0cf5cc9cf38a3c0a4edd519b26673b89a3fe475b437f95634c7c1',
        'cmmc-poam' => 'ce1043203f49ea4862709f5bc41726916f62c7adbcd4bdb1753694bc11e209b7',
        'cmmc-ssp' => 'd1c027141643c2815944d79144c62bc7a33606c37cd66c3f989d6b6908102439',
        'cui-handling-policy' => '1c1dd96fb3fef931dfa4ded7eebf5780d230313443b8f2d424be6aa5cab6fa4b',
        'data-classification-policy' => '7843107c0bd73c12aa7af240413e71c38f72a1679187d8e70a4f012b7ff75b48',
        'encryption-policy' => '62105cf5311459744e097d98271cce75ba0671e7314599cbd2084a82e22b6349',
        'hipaa-baa-checklist' => '5a7c81d4c720ca53fabd10fc49b4b17e51cab6951266f2e454bcba698c5f33e8',
        'hipaa-breach-notification' => 'bcfbf8372eef4c5227245520f63562c5555b3c4e9331dc070966643956d78320',
        'hipaa-risk-analysis' => '7b1412a79e830688326e6d2f9f7b3e837326c43db6157b70bbd76bdfa5d6c7e7',
        'incident-response' => 'eb1ef7c152fa08d90f7d6e8598c1cb5795719405864d7f6122548e6e2f40c054',
        'information-security-policy' => '2712a399f40c85bb5f779f52ec5dfb7a03a9036fd5f867af446330c44cd0f8df',
        'logging-monitoring-policy' => '8ef5493a0a07922e17964817ac89c9df20135b38c85abcafe7d9becd308e43cb',
        'mobile-byod-policy' => 'a1d90e96acc22ce1911be8ed032b46d7a7b6c8847e613010f4cbc9cf48b4a0fc',
        'password-mfa-policy' => '043a8cae599ec3b04883c9d5abfc98bcd9ee6ed550a57aeef672dca496615b5f',
        'remote-access-policy' => '497d64057d198841b46a88c3d61acdffc8346f768ce6c06629941bac9e2b07ee',
        'retention-disposal' => 'a52324535f5534eb7d092fbbe7f734216ef045e1ae8f951be043e3d809d3e21b',
        'risk-management-policy' => '62e2fa039286944933679839784215cc4ea8b0df46f65b367ce5e246e112d878',
        'security-awareness-policy' => '411ad0a543c1e477f5a6f4666da0e6577b3aafe5b81496f5e2a6bf6f5d553639',
        'vendor-risk-policy' => '0c7a6c726caf9c5f36afaaae46b24f407d8a186556ccd0232a6bc089e3f2ad04',
        'vulnerability-patch-policy' => 'c6214098745d09f1627a8800918205497342081550e914e8b29ff9ffef2ef6b3',
        'wisp-ftc' => 'b1e06df176604a5ebf60e01ffb427dfb16f0a28bf3720e93c98488d17da86651',
    ];
    foreach ($replace as $slug => $old) {
        $file = APP_ROOT . "/db/templates/$slug.html";
        if (!is_file($file)) {
            continue;
        }
        $new = (string) file_get_contents($file);
        $row = Align\DB::one('SELECT id, body_html FROM document_templates WHERE slug = ? AND is_builtin = 1', [$slug]);
        if ($row && hash('sha256', (string) $row['body_html']) === $old) {
            Align\DB::run('UPDATE document_templates SET body_html = ? WHERE id = ?', [$new, $row['id']]);
        }
        // a template correction still waiting for an admin's answer offers the new body (as 105)
        if (Align\DB::value("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'content_corrections'")) {
            Align\DB::run("UPDATE content_corrections SET new_value = ? WHERE kind = 'template' AND field = 'body_html' AND status = 'pending' AND SHA2(new_value, 256) = ?", [$new, $old]);
        }
    }
};
