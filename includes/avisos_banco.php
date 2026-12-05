<?php

// Avisos do banco, lado do sistema: pagamento avisado pelo webhook (boleto
// e Pix), conferência de boletos e o cadastro do aviso no banco. A leitura
// dos avisos e as chamadas ao Itaú ficam na integração bancária; aqui fica
// o que mexe nas parcelas e contas deste sistema. O fluxo do Itaú:
//
//   1. O sistema gera um client_id/client_secret só do webhook e cadastra no
//      Itaú (POST /notificacoes_boletos) a URL do webhook e a URL de token.
//   2. Quando um boleto é pago, o Itaú pede um token em
//      /webhook/itau/token.php (OAuth 2.0 client_credentials, com aquele
//      client_id/secret) e chama /webhook/itau/boletos.php com ele.
//   3. O webhook grava o aviso cru em webhook_eventos e dá baixa na parcela.
//
// Tipos: BAIXA_OPERACIONAL = o pagamento foi feito (o dinheiro ainda não
// caiu); BAIXA_EFETIVA = liquidado, crédito na conta. A parcela é baixada no
// primeiro dos dois que chegar; o segundo só fica registrado.

// Validade do token que o sistema entrega ao Itaú.
const WEBHOOK_TOKEN_SEGUNDOS = 3600;

/**
 * URLs públicas que o Itaú vai chamar, a partir do endereço por onde o
 * administrador está acessando o sistema agora.
 */
function urlsWebhookItau(): array
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $base = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . publicUrl('');

    return [
        'token' => $base . '/webhook/itau/token.php',
        'webhook' => $base . '/webhook/itau/boletos.php',
        // Cadastrada SEM o "/pix": o Itaú acrescenta ao avisar
        // (chama .../pix.php/pix) — orientação do manual do Itaú.
        'pix' => $base . '/webhook/itau/pix.php',
    ];
}

// O Itaú só chama endereço público com HTTPS.
function pendenciaUrlWebhook(string $url): ?string
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    if (!str_starts_with($url, 'https://')) {
        return 'O sistema está sendo acessado sem HTTPS. O Itaú só chama URLs https:// — acesse pelo endereço público com HTTPS para cadastrar.';
    }
    if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) || !str_contains($host, '.')) {
        return 'O endereço atual (' . $host . ') não é acessível pela internet. Cadastre a partir do endereço público do sistema.';
    }
    return null;
}

/**
 * Gera (ou troca) o par client_id/client_secret que o Itaú usa para pedir
 * token ao sistema. Trocar invalida os tokens já emitidos — e o cadastro
 * no Itaú precisa ser refeito com o par novo.
 */
function gerarCredenciaisWebhook(PDO $pdo, int $contaId): array
{
    $clientId = 'itau-wh-' . $contaId . '-' . bin2hex(random_bytes(8));
    $clientSecret = bin2hex(random_bytes(32));

    $stmt = $pdo->prepare('UPDATE contas_bancarias SET webhook_client_id = ?, webhook_client_secret_cripto = ? WHERE id = ?');
    $stmt->execute([$clientId, criptografar($clientSecret), $contaId]);
    $pdo->prepare('DELETE FROM webhook_tokens WHERE conta_bancaria_id = ?')->execute([$contaId]);

    return ['client_id' => $clientId, 'client_secret' => $clientSecret];
}

/**
 * Chamada autenticada (token OAuth + certificado) às APIs do Itaú
 * (itauChamarApi, na integração bancária).
 * Retorna ['ok' => bool, 'status' => int, 'mensagem' => string, 'resposta' => mixed].
 */
function chamarApiNotificacoesItau(PDO $pdo, array $conta, string $metodo, string $caminho, ?array $corpo = null,
    ?string $urlBase = null, ?string $operacao = null): array
{
    return itauChamarApi($conta, $metodo, $caminho, $corpo, $urlBase, $operacao, contextoItau($pdo, $conta));
}

/**
 * Cadastra no Itaú os dois tipos de notificação (baixa operacional e
 * efetiva) apontando para o webhook deste sistema.
 */
function cadastrarWebhookItau(PDO $pdo, array $conta, array $urls, float $valorMinimo = 0.01): array
{
    $clientSecret = descriptografar($conta['webhook_client_secret_cripto']);
    if (!$conta['webhook_client_id'] || $clientSecret === null) {
        return ['ok' => false, 'status' => 0, 'mensagem' => 'Gere as credenciais do webhook antes de cadastrar.', 'resposta' => null];
    }

    $corpo = itauCorpoCadastroWebhook($conta, $urls, $conta['webhook_client_id'], $clientSecret, $valorMinimo);
    if ($corpo === null) {
        return ['ok' => false, 'status' => 0, 'mensagem' => 'Confira agência, conta e dígito da conta bancária: o Itaú identifica o beneficiário por eles (4 + 7 + 1 dígitos).', 'resposta' => null];
    }

    $resultado = itauCadastrarWebhook($conta, $corpo, contextoItau($pdo, $conta));

    // Já cadastrado (ex.: com o endereço antigo do sistema): o Itaú não
    // atualiza — apaga os cadastros destes tipos e cadastra de novo.
    if (!$resultado['ok'] && $resultado['status'] === 422 && str_contains(mb_strtolower($resultado['mensagem'], 'UTF-8'), 'já cadastrad')) {
        $existentes = listarWebhooksItau($pdo, $conta);
        $doTipo = array_filter($existentes['cadastros'], fn ($c) => in_array($c['tipo_notificacao'] ?? '', ITAU_TIPOS_NOTIFICACAO, true));
        $jaIgual = $doTipo && !array_filter($doTipo, fn ($c) => ($c['webhook_url'] ?? '') !== $urls['webhook'] || ($c['webhook_oauth_url'] ?? $urls['token']) !== $urls['token']);
        if ($jaIgual) {
            $pdo->prepare('UPDATE contas_bancarias SET webhook_cadastrado_em = NOW() WHERE id = ?')->execute([$conta['id']]);
            return ['ok' => true, 'status' => 200, 'mensagem' => 'O Itaú já estava avisando neste endereço.', 'resposta' => $existentes['resposta']];
        }
        $antigos = [];
        foreach ($doTipo as $c) {
            $exclusao = excluirWebhookItau($pdo, $conta, (string) ($c['id_notificacao_boleto'] ?? ''));
            if (!$exclusao['ok']) {
                return ['ok' => false, 'status' => $exclusao['status'], 'mensagem' => 'Para trocar o endereço, o cadastro antigo (' . ($c['webhook_url'] ?? '') . ') precisa sair, mas o Itaú não deixou: ' . $exclusao['mensagem'], 'resposta' => $exclusao['resposta']];
            }
            $antigos[] = $c['webhook_url'] ?? '';
        }
        $resultado = itauCadastrarWebhook($conta, $corpo, contextoItau($pdo, $conta));
        $resultado['mensagem'] = $resultado['ok']
            ? 'Endereço do aviso trocado no Itaú' . ($antigos ? ' (antes: ' . implode(', ', array_unique($antigos)) . ')' : '') . '.'
            : 'O cadastro antigo saiu, mas o novo não entrou — clique em "Cadastrar no Itaú" de novo: ' . $resultado['mensagem'];
    }
    if ($resultado['ok']) {
        $pdo->prepare('UPDATE contas_bancarias SET webhook_cadastrado_em = NOW() WHERE id = ?')->execute([$conta['id']]);
    }
    return $resultado;
}

// O que está cadastrado no Itaú para o beneficiário desta conta.
function listarWebhooksItau(PDO $pdo, array $conta): array
{
    return itauListarWebhooks($conta, contextoItau($pdo, $conta));
}

function excluirWebhookItau(PDO $pdo, array $conta, string $idNotificacao): array
{
    return itauExcluirWebhook($conta, $idNotificacao, contextoItau($pdo, $conta));
}

// ---------------------------------------------------------------------
// Aviso de Pix na hora (webhook Pix): um endereço por chave Pix
// ---------------------------------------------------------------------

// O que está cadastrado no Itaú para a chave Pix da conta (404 = nada).
function consultarWebhookPixItau(PDO $pdo, array $conta): array
{
    return itauConsultarWebhookPix($conta, contextoItau($pdo, $conta));
}

// Cadastra (ou troca) o endereço do aviso de Pix desta chave.
function cadastrarWebhookPixItau(PDO $pdo, array $conta, string $url): array
{
    $resultado = itauCadastrarWebhookPix($conta, $url, contextoItau($pdo, $conta));
    if ($resultado['ok']) {
        $pdo->prepare('UPDATE contas_bancarias SET webhook_pix_cadastrado_em = NOW() WHERE id = ?')->execute([$conta['id']]);
    }
    return $resultado;
}

function excluirWebhookPixItau(PDO $pdo, array $conta): array
{
    $resultado = itauExcluirWebhookPix($conta, contextoItau($pdo, $conta));
    if ($resultado['ok']) {
        $pdo->prepare('UPDATE contas_bancarias SET webhook_pix_cadastrado_em = NULL WHERE id = ?')->execute([$conta['id']]);
    }
    return $resultado;
}

/**
 * Processa um Pix avisado pelo Itaú ({"pix": [{endToEndId, txid, valor,
 * horario, ...}]}). O aviso não é aceito de olhos fechados: o Pix é
 * confirmado na API do banco (GET /pix/{endToEndId}) antes da baixa — um
 * aviso falso não baixa nada. Pix sem txid de boleto do sistema (pagamento
 * avulso na chave) só fica registrado.
 * Retorna ['status' => ..., 'mensagem' => ..., 'repetir' => bool]; repetir =
 * falha nossa ou do banco na confirmação, para o Itaú reenviar o aviso.
 */
function processarAvisoPixItau(PDO $pdo, array $pix): array
{
    $lido = itauLerAvisoPix($pix);
    $txid = $lido['txid'];
    $endToEnd = $lido['end_to_end'];
    $valorAvisado = $lido['valor'];
    $dataPagamento = $lido['data'] ?? date('Y-m-d');

    $cobranca = null;
    if ($txid !== '') {
        $stmt = $pdo->prepare("SELECT * FROM cobrancas_bancarias WHERE txid = ? AND status IN ('registrada', 'paga') ORDER BY id DESC LIMIT 1");
        $stmt->execute([$txid]);
        $cobranca = $stmt->fetch() ?: null;
    }
    $conta = null;
    if ($cobranca) {
        $stmt = $pdo->prepare('SELECT * FROM contas_bancarias WHERE id = ?');
        $stmt->execute([$cobranca['conta_bancaria_id']]);
        $conta = $stmt->fetch() ?: null;
    } elseif (!empty($lido['chave'])) {
        $stmt = $pdo->prepare('SELECT * FROM contas_bancarias WHERE chave_pix = ? LIMIT 1');
        $stmt->execute([$lido['chave']]);
        $conta = $stmt->fetch() ?: null;
    }
    if ($conta) {
        definirContaRequisicaoWebhook((int) $conta['id']);
    }

    $stmt = $pdo->prepare(
        "INSERT INTO webhook_eventos (conta_bancaria_id, requisicao_id, tipo_notificacao, nosso_numero, cobranca_id, conta_receber_id, valor_pago, data_pagamento, payload, ip)
         VALUES (?, ?, 'PIX', ?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([
        $conta['id'] ?? null, idRequisicaoWebhook(), $cobranca['nosso_numero'] ?? null, $cobranca['id'] ?? null, $cobranca['conta_receber_id'] ?? null,
        $valorAvisado, $dataPagamento, json_encode($pix, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), enderecoIpAtual(),
    ]);
    $eventoId = (int) $pdo->lastInsertId();
    $resultado = function (string $status, string $mensagem, bool $repetir = false) use ($pdo, $eventoId) {
        $pdo->prepare('UPDATE webhook_eventos SET status = ?, mensagem = ? WHERE id = ?')
            ->execute([$status, mb_strimwidth($mensagem, 0, 255, '…', 'UTF-8'), $eventoId]);
        return ['status' => $status, 'mensagem' => $mensagem, 'repetir' => $repetir];
    };

    if (!$cobranca) {
        return $resultado('ignorado', $txid !== '' ? "Pix com txid {$txid}, que não é de boleto do sistema." : 'Pix avulso na chave (sem txid) — não é de boleto do sistema.');
    }
    if ($endToEnd === '' || !$conta) {
        return $resultado('erro', 'Aviso sem endToEndId — não dá para confirmar no banco.');
    }

    // Confirma no banco que o Pix existe, é deste QR Code e com este valor.
    contextoChamadaBanco(['conta_receber_id' => (int) $cobranca['conta_receber_id']]);
    $confirmacao = itauConfirmarPix($conta, $endToEnd, contextoItau($pdo, $conta));
    if ($confirmacao['status'] === 404) {
        return $resultado('erro', 'O banco não confirma este Pix (endToEndId não existe) — nada baixado.');
    }
    if (!$confirmacao['ok'] || !is_array($confirmacao['resposta'])) {
        return $resultado('erro', 'Não foi possível confirmar o Pix no banco: ' . $confirmacao['mensagem'] . ' O Itaú reenviará o aviso.', true);
    }
    $banco = $confirmacao['resposta'];
    if (trim((string) ($banco['txid'] ?? '')) !== $txid) {
        return $resultado('erro', 'O Pix confirmado no banco é de outro QR Code (txid diferente) — nada baixado.');
    }
    $confirmado = itauLerAvisoPix($banco);
    $valorBanco = $confirmado['valor'] ?? $valorAvisado;
    $dataBanco = $confirmado['data'] ?? $dataPagamento;

    $baixa = baixarCobrancaPeloBanco($pdo, $cobranca, $valorBanco, $dataBanco, 'Pix', 'Itaú (Pix)');
    return $resultado($baixa['status'], $baixa['mensagem']);
}

// ---------------------------------------------------------------------
// Lado servidor: o que o Itaú chama
// ---------------------------------------------------------------------

/**
 * Confere client_id/client_secret e emite um token de acesso ao webhook.
 * Retorna ['conta_bancaria_id' => int, 'resposta' => corpo OAuth], ou null
 * para credencial inválida.
 */
function emitirTokenWebhook(PDO $pdo, string $clientId, string $clientSecret): ?array
{
    if ($clientId === '' || $clientSecret === '') {
        return null;
    }
    $stmt = $pdo->prepare("SELECT id, webhook_client_secret_cripto FROM contas_bancarias WHERE webhook_client_id = ? AND ativo = 1 AND integracao = 'itau'");
    $stmt->execute([$clientId]);
    $conta = $stmt->fetch();
    $secretSalvo = $conta ? descriptografar($conta['webhook_client_secret_cripto']) : null;
    if ($secretSalvo === null || !hash_equals($secretSalvo, $clientSecret)) {
        return null;
    }

    $pdo->exec('DELETE FROM webhook_tokens WHERE expira_em < NOW()');

    $token = bin2hex(random_bytes(32));
    $stmt = $pdo->prepare('INSERT INTO webhook_tokens (token_hash, conta_bancaria_id, expira_em) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))');
    $stmt->execute([hash('sha256', $token), $conta['id'], WEBHOOK_TOKEN_SEGUNDOS]);

    return [
        'conta_bancaria_id' => (int) $conta['id'],
        'resposta' => ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => WEBHOOK_TOKEN_SEGUNDOS],
    ];
}

// Conta bancária dona do token, ou null se o token não vale.
function contaPorTokenWebhook(PDO $pdo, string $token): ?array
{
    if ($token === '') {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT cb.* FROM webhook_tokens wt JOIN contas_bancarias cb ON cb.id = wt.conta_bancaria_id
         WHERE wt.token_hash = ? AND wt.expira_em > NOW()'
    );
    $stmt->execute([hash('sha256', $token)]);
    return $stmt->fetch() ?: null;
}

// O servidor (Apache com PHP-FPM/CGI) às vezes não repassa o Authorization
// para $_SERVER — por isso as alternativas.
function cabecalhoAuthorization(): string
{
    $valor = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($valor === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $nome => $conteudo) {
            if (strtolower($nome) === 'authorization') {
                $valor = $conteudo;
            }
        }
    }
    return trim((string) $valor);
}

/**
 * Processa um aviso: acha a cobrança pelo nosso número e dá baixa na
 * parcela. Grava o resultado no evento já registrado. Nunca lança exceção
 * por regra de negócio — só por falha de banco de dados (aí o webhook
 * responde 500 e o Itaú tenta de novo).
 */
function processarNotificacaoBoletoItau(PDO $pdo, array $conta, array $aviso, int $eventoId): array
{
    // Leitura do aviso na integração bancária. Sem tipo, fica o código da
    // liquidação (LIQUIDACAO_06), para dar para ver qual aviso chegou.
    $lido = itauLerAvisoBoleto($aviso);
    $tipo = $lido['tipo'];
    $nossoNumero = $lido['nosso_numero'];
    $valorPago = $lido['valor_pago'];
    $dataPagamento = $lido['data_pagamento'];
    $idBeneficiario = $lido['id_beneficiario'];

    $resultado = function (string $status, string $mensagem, ?array $cobranca = null) use ($pdo, $eventoId, $tipo, $nossoNumero, $valorPago, $dataPagamento) {
        $stmt = $pdo->prepare(
            'UPDATE webhook_eventos SET status = ?, mensagem = ?, tipo_notificacao = ?, nosso_numero = ?, valor_pago = ?,
                    data_pagamento = ?, cobranca_id = ?, conta_receber_id = ? WHERE id = ?'
        );
        $stmt->execute([
            $status, mb_strimwidth($mensagem, 0, 255, '…', 'UTF-8'), $tipo ?: null, $nossoNumero, $valorPago,
            $dataPagamento, $cobranca['id'] ?? null, $cobranca['conta_receber_id'] ?? null, $eventoId,
        ]);
        return ['status' => $status, 'mensagem' => $mensagem];
    };

    if ($idBeneficiario !== '' && $idBeneficiario !== idBeneficiarioItau($conta)) {
        return $resultado('ignorado', "Aviso de outro beneficiário ({$idBeneficiario}).");
    }
    if (!$nossoNumero) {
        return $resultado('erro', 'Aviso sem nosso número — confira o payload.');
    }

    $stmt = $pdo->prepare('SELECT * FROM cobrancas_bancarias WHERE conta_bancaria_id = ? AND nosso_numero = ?');
    $stmt->execute([$conta['id'], $nossoNumero]);
    $cobranca = $stmt->fetch();
    if (!$cobranca) {
        $pagador = $lido['nome_pagador'];
        criarNotificacao($pdo, 'pagamento', 'Pagamento de boleto não identificado',
            'Nosso número ' . formatarNossoNumeroItau($nossoNumero) . ($valorPago ? ' · ' . formatMoney($valorPago) : '')
            . ($pagador !== '' ? ' · pago por ' . $pagador : '') . ' — nenhuma cobrança no sistema.');
        return $resultado('nao_encontrado', 'Nenhuma cobrança com o nosso número ' . formatarNossoNumeroItau($nossoNumero) . '.');
    }

    $baixa = baixarCobrancaPeloBanco($pdo, $cobranca, $valorPago, $dataPagamento, $tipo ?: 'webhook', 'Itaú (webhook)');
    return $resultado($baixa['status'], $baixa['mensagem'], $cobranca);
}

/**
 * Baixa a parcela de uma cobrança que o banco diz estar paga — usada pelos
 * avisos de boleto e de Pix. Retorna
 * ['status' => 'processado'|'ignorado', 'mensagem' => string].
 */
function baixarCobrancaPeloBanco(PDO $pdo, array $cobranca, ?float $valorPago, ?string $dataPagamento, string $tipo, string $autor): array
{
    $resultado = fn (string $status, string $mensagem) => ['status' => $status, 'mensagem' => $mensagem];

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT cr.*, a.nome AS aluno_nome FROM contas_receber cr LEFT JOIN alunos a ON a.id = cr.aluno_id WHERE cr.id = ? FOR UPDATE'
        );
        $stmt->execute([$cobranca['conta_receber_id']]);
        $parcela = $stmt->fetch();

        $pdo->prepare("UPDATE cobrancas_bancarias SET status = 'paga' WHERE id = ?")->execute([$cobranca['id']]);

        if ($parcela['status'] === 'pago') {
            $pdo->commit();
            return $resultado('ignorado', 'Parcela já estava baixada' . ($tipo ? " ({$tipo} registrado)" : '') . '.');
        }

        $link = $parcela['aluno_id'] ? '/alunos/form.php?id=' . (int) $parcela['aluno_id'] . '&tab=financeiro' : '/financeiro/contas_receber/listar.php';

        if ($parcela['status'] === 'cancelado') {
            $pdo->commit();
            criarNotificacao($pdo, 'pagamento', 'Boleto pago de parcela cancelada',
                ($parcela['aluno_nome'] ?: $parcela['descricao']) . ' pagou ' . formatMoney($valorPago ?? $cobranca['valor']) . '. Verifique a devolução ou reative a parcela.', $link, (int) $parcela['id']);
            return $resultado('ignorado', 'Pagamento de parcela cancelada — não baixada; avisado no sino.');
        }

        $valorRecebido = $valorPago ?? (float) $cobranca['valor'];
        $dataRecebimento = $dataPagamento ?? date('Y-m-d');

        $stmt = $pdo->prepare("UPDATE contas_receber SET status = 'pago', data_recebimento = ?, valor_recebido = ?, baixa_origem = 'banco' WHERE id = ?");
        $stmt->execute([$dataRecebimento, $valorRecebido, $parcela['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    confirmarMatriculaPorPagamento($pdo, (int) $parcela['id']);
    sincronizarDocumentosPelaParcela($pdo, (int) $parcela['id']);

    $stmt = $pdo->prepare('SELECT * FROM contas_bancarias WHERE id = ?');
    $stmt->execute([$cobranca['conta_bancaria_id']]);
    registrarTarifaBanco($pdo, $stmt->fetch() ?: null, 'liquidacao', (int) $parcela['id'], (int) $cobranca['id'], $dataRecebimento);

    $descricao = 'Conta a receber recebida pelo banco (' . $tipo . '): ' . $parcela['descricao'] . ' - ' . formatMoney($valorRecebido);
    $usuarioId = function_exists('usuarioLogado') && usuarioLogado() ? usuarioAtualId() : null;
    registrarAtividadeUsuario($usuarioId, $autor, 'contas_receber', 'baixa', $descricao);
    criarNotificacao($pdo, 'pagamento', 'Pagamento recebido',
        ($parcela['aluno_nome'] ?: $parcela['descricao']) . ' · ' . formatMoney($valorRecebido), $link, (int) $parcela['id']);

    return $resultado('processado', 'Parcela baixada: ' . formatMoney($valorRecebido) . ' em ' . formatDate($dataRecebimento)
        . ($valorPago === null ? ' (aviso sem valor pago — usado o valor da cobrança)' : '') . '.');
}

/**
 * Registro bruto das chamadas recebidas (tela Webhook › Registro), com os
 * avisos de pagamento que cada uma gerou.
 */
function buscarRequisicoesWebhook(PDO $pdo, array $filtros, int $pagina = 1, int $porPagina = 50): array
{
    $condicoes = [];
    $parametros = [];
    if (!empty($filtros['data_inicio'])) {
        $condicoes[] = 'wr.criado_em >= ?';
        $parametros[] = $filtros['data_inicio'] . ' 00:00:00';
    }
    if (!empty($filtros['data_fim'])) {
        $condicoes[] = 'wr.criado_em <= ?';
        $parametros[] = $filtros['data_fim'] . ' 23:59:59';
    }
    if (!empty($filtros['endpoint'])) {
        $condicoes[] = 'wr.endpoint = ?';
        $parametros[] = $filtros['endpoint'];
    }
    if (!empty($filtros['conta_bancaria_id'])) {
        $condicoes[] = 'wr.conta_bancaria_id = ?';
        $parametros[] = (int) $filtros['conta_bancaria_id'];
    }
    if (($filtros['resultado'] ?? '') === 'ok') {
        $condicoes[] = 'wr.status_http BETWEEN 200 AND 299';
    } elseif (($filtros['resultado'] ?? '') === 'falha') {
        $condicoes[] = '(wr.status_http IS NULL OR wr.status_http NOT BETWEEN 200 AND 299)';
    }
    if (!empty($filtros['busca'])) {
        // Nosso número, CPF, valor... qualquer coisa que esteja no corpo.
        $condicoes[] = 'wr.corpo LIKE ?';
        $parametros[] = '%' . $filtros['busca'] . '%';
    }
    $where = $condicoes ? 'WHERE ' . implode(' AND ', $condicoes) : '';

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM webhook_requisicoes wr {$where}");
    $stmt->execute($parametros);
    $total = (int) $stmt->fetchColumn();

    $pagina = max(1, $pagina);
    $offset = ($pagina - 1) * $porPagina;
    $stmt = $pdo->prepare(
        "SELECT wr.*, cb.apelido AS conta_apelido FROM webhook_requisicoes wr
         LEFT JOIN contas_bancarias cb ON cb.id = wr.conta_bancaria_id
         {$where} ORDER BY wr.id DESC LIMIT {$porPagina} OFFSET {$offset}"
    );
    $stmt->execute($parametros);
    $itens = $stmt->fetchAll();

    $eventos = [];
    if ($itens) {
        $ids = array_column($itens, 'id');
        $stmt = $pdo->prepare(
            'SELECT we.*, cr.descricao AS parcela_descricao FROM webhook_eventos we
             LEFT JOIN contas_receber cr ON cr.id = we.conta_receber_id
             WHERE we.requisicao_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY we.id'
        );
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $evento) {
            $eventos[$evento['requisicao_id']][] = $evento;
        }
    }

    return [
        'itens' => $itens,
        'eventos' => $eventos,
        'total' => $total,
        'pagina' => $pagina,
        'total_paginas' => max(1, (int) ceil($total / $porPagina)),
    ];
}

function statusEventoWebhook(): array
{
    return [
        'processado' => ['success', 'Baixado'],
        'ignorado' => ['secondary', 'Ignorado'],
        'nao_encontrado' => ['warning', 'Não encontrado'],
        'erro' => ['danger', 'Erro'],
        'recebido' => ['info', 'Recebido'],
    ];
}

// JSON indentado para leitura; texto que não é JSON volta como veio.
function formatarJsonLeitura(?string $texto): string
{
    if ($texto === null || $texto === '') {
        return '';
    }
    $json = json_decode($texto, true);
    return $json === null ? $texto : json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Confere um boleto no Itaú e resolve o que der para resolver sozinho:
 *   - pago no banco → baixa a parcela (como o aviso do webhook);
 *   - baixado no banco sem pagamento → o boleto sai da parcela (o nosso
 *     número não vale mais) e fica no histórico dela, com a data da baixa
 *     informada pelo banco.
 * $cobranca é a linha de cobrancas_bancarias com parcela_status (status da
 * parcela). Usada pela tela Conferir boletos e pela conferência automática.
 * Retorna ['resultado' => 'baixado'|'baixado_banco'|'aberto'|'atencao'|'erro'|'ok', 'mensagem' => string].
 */
function conferirCobrancaItau(PDO $pdo, array $conta, array $cobranca, string $autor): array
{
    $resposta = fn (string $resultado, string $mensagem) => ['resultado' => $resultado, 'mensagem' => $mensagem];
    if ($cobranca['status'] !== 'registrada' || $cobranca['parcela_status'] !== 'pendente') {
        return $resposta('ok', 'Já estava resolvido no sistema.');
    }

    $r = consultarBoletoItau($pdo, $conta, (int) $cobranca['nosso_numero'], (int) $cobranca['conta_receber_id']);
    if (!$r['ok']) {
        return $resposta('erro', $r['mensagem']);
    }
    if (!$r['boleto']) {
        return $resposta('atencao', 'O Itaú não encontrou este boleto.');
    }

    $lido = itauLerSituacaoBoleto($r['boleto']);
    if ($lido['situacao'] === 'pago') {
        $baixa = baixarCobrancaPeloBanco($pdo, $cobranca, $lido['valor_pago'], $lido['data_pagamento'], 'consulta', $autor);
        return $resposta('baixado', $baixa['mensagem']);
    }

    if ($lido['situacao'] === 'baixado') {
        // Data e motivo da baixa vêm do banco (não é o dia da consulta).
        $dataBaixa = $lido['data_baixa'];
        $motivo = $lido['motivo'];
        $numero = formatarNossoNumeroItau((int) $cobranca['nosso_numero']);
        $pdo->prepare("UPDATE cobrancas_bancarias SET status = 'baixada', mensagem_erro = NULL WHERE id = ? AND status = 'registrada'")
            ->execute([$cobranca['id']]);
        $texto = "Boleto nº {$numero} baixado no Itaú" . ($dataBaixa ? ' em ' . formatDate($dataBaixa) : '') . ($motivo !== '' ? " ({$motivo})" : '')
            . ', sem pagamento.';
        registrarHistoricoParcela($pdo, (int) $cobranca['conta_receber_id'], 'boleto_baixado', $texto, $dataBaixa);
        return $resposta('baixado_banco', 'Baixado no Itaú' . ($dataBaixa ? ' em ' . formatDate($dataBaixa) : '') . ($motivo !== '' ? " ({$motivo})" : '')
            . ' sem pagamento.');
    }

    return $resposta('aberto', $lido['texto'] ?: 'Em aberto');
}

/**
 * Contas que entram na conferência de boletos: ativas e com integração que
 * este sistema sabe usar. $soId: só aquela conta (se ela entra).
 */
function contasConferenciaBoletos(PDO $pdo, ?int $soId = null): array
{
    $marcas = implode(',', array_fill(0, count(INTEGRACOES_DO_SISTEMA), '?'));
    $stmt = $pdo->prepare("SELECT * FROM contas_bancarias WHERE ativo = 1 AND integracao IN ({$marcas})" . ($soId ? ' AND id = ?' : '') . ' ORDER BY padrao DESC, apelido');
    $stmt->execute(array_merge(INTEGRACOES_DO_SISTEMA, $soId ? [$soId] : []));
    return $stmt->fetchAll();
}

/**
 * Filtro da conferência (tela Contas bancárias): conta (0 = todas) e período
 * de vencimento. Sem filtro: os vencidos até ontem.
 * Retorna ['conta' => int, 'de' => 'Y-m-d'|'', 'ate' => 'Y-m-d'|''].
 */
function filtroConferenciaBoletos(array $get): array
{
    $data = fn (string $campo) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($get[$campo] ?? '')) ? $get[$campo] : '';
    $filtrou = isset($get['de']) || isset($get['ate']);
    return [
        'conta' => (int) ($get['conta'] ?? 0),
        'de' => $data('de'),
        'ate' => $filtrou ? $data('ate') : date('Y-m-d', strtotime('-1 day')),
    ];
}

/**
 * Boletos registrados de parcelas ainda pendentes, das contas da
 * conferência, no filtro. $resumo: só quantidade e total por conta.
 */
function boletosAbertosConferencia(PDO $pdo, array $filtro, bool $resumo = false): array
{
    $contas = array_column(contasConferenciaBoletos($pdo, $filtro['conta'] ?: null), 'id');
    if (!$contas) {
        return [];
    }
    $sql = ' FROM cobrancas_bancarias cb
         JOIN contas_receber cr ON cr.id = cb.conta_receber_id
         LEFT JOIN alunos a ON a.id = cr.aluno_id
         WHERE cb.conta_bancaria_id IN (' . implode(',', array_map('intval', $contas)) . ") AND cb.status = 'registrada' AND cr.status = 'pendente' AND cr.excluido_em IS NULL"
        . ($filtro['de'] !== '' ? ' AND cb.data_vencimento >= ?' : '') . ($filtro['ate'] !== '' ? ' AND cb.data_vencimento <= ?' : '');
    $parametros = array_values(array_filter([$filtro['de'], $filtro['ate']]));
    $stmt = $pdo->prepare($resumo
        ? 'SELECT cb.conta_bancaria_id, COUNT(*) AS qtd, COALESCE(SUM(cb.valor), 0) AS total' . $sql . ' GROUP BY cb.conta_bancaria_id'
        : 'SELECT cb.id, cb.conta_bancaria_id, cb.nosso_numero, cb.valor, cb.data_vencimento, cr.descricao, a.nome AS aluno' . $sql . ' ORDER BY cb.data_vencimento, cb.id');
    $stmt->execute($parametros);
    return $resumo ? array_column($stmt->fetchAll(), null, 'conta_bancaria_id') : $stmt->fetchAll();
}

/**
 * Conferência automática (rotina "emails" do cron, a cada 5 minutos): cada
 * conta do Itaú com horário marcado é conferida uma vez por dia, na primeira
 * passada depois do horário. A conta é "reservada" antes de começar, então
 * duas rotinas ao mesmo tempo não conferem a mesma conta. O sino só é usado
 * quando algo deu errado; o resto fica no resumo da tela Conferir boletos.
 * Retorna quantas contas foram conferidas.
 */
function conferenciaAutomaticaBoletos(PDO $pdo): int
{
    $contas = $pdo->query(
        "SELECT * FROM contas_bancarias
          WHERE integracao = 'itau' AND ativo = 1 AND conferencia_horario IS NOT NULL
            AND NOW() >= TIMESTAMP(CURDATE(), conferencia_horario)
            AND (conferencia_ultima_em IS NULL OR conferencia_ultima_em < TIMESTAMP(CURDATE(), conferencia_horario))"
    )->fetchAll();

    $feitas = 0;
    foreach ($contas as $conta) {
        $reserva = $pdo->prepare(
            'UPDATE contas_bancarias SET conferencia_ultima_em = NOW()
              WHERE id = ? AND (conferencia_ultima_em IS NULL OR conferencia_ultima_em < TIMESTAMP(CURDATE(), conferencia_horario))'
        );
        $reserva->execute([$conta['id']]);
        if ($reserva->rowCount() !== 1) {
            continue;
        }

        $stmt = $pdo->prepare(
            "SELECT cb.*, cr.status AS parcela_status, cr.descricao, a.nome AS aluno
               FROM cobrancas_bancarias cb
               JOIN contas_receber cr ON cr.id = cb.conta_receber_id
               LEFT JOIN alunos a ON a.id = cr.aluno_id
              WHERE cb.conta_bancaria_id = ? AND cb.status = 'registrada' AND cr.status = 'pendente' AND cr.excluido_em IS NULL"
            . ($conta['conferencia_periodo'] === 'todos' ? '' : ' AND cb.data_vencimento < CURDATE()')
            . ' ORDER BY cb.data_vencimento, cb.id'
        );
        $stmt->execute([$conta['id']]);
        $cobrancas = $stmt->fetchAll();

        $cont = ['baixado' => 0, 'baixado_banco' => 0, 'atencao' => 0, 'erro' => 0];
        $itens = []; // o que não estava simplesmente em aberto, para a tela
        $primeiroErro = '';
        $errosSeguidos = 0;
        $conferidos = 0;
        // Auditoria do banco: só o que mudou (pago / baixado) e os erros.
        $espera = &auditoriaBancoEmEspera();
        $espera = [];
        try {
            foreach ($cobrancas as $i => $cobranca) {
                // Banco fora do ar / token recusado: para e tenta amanhã (ou no "Conferir agora").
                if ($errosSeguidos >= 5) {
                    break;
                }
                if ($i > 0) {
                    sleep(1); // devagar: no máximo 1 consulta por segundo ao banco
                }
                // Relê a conta: o token pedido na 1ª consulta fica salvo nela e é
                // reaproveitado nas próximas (sem isso, um token novo por boleto).
                $atual = $pdo->prepare('SELECT * FROM contas_bancarias WHERE id = ?');
                $atual->execute([$conta['id']]);
                $conta = $atual->fetch() ?: $conta;
                $r = conferirCobrancaItau($pdo, $conta, $cobranca, 'Itaú (conferência automática)');
                if (in_array($r['resultado'], ['baixado', 'baixado_banco'], true)) {
                    gravarAuditoriaBancoEmEspera();
                }
                $espera = [];
                $conferidos++;
                $errosSeguidos = $r['resultado'] === 'erro' ? $errosSeguidos + 1 : 0;
                if (!isset($cont[$r['resultado']])) {
                    continue;
                }
                $cont[$r['resultado']]++;
                $primeiroErro = $primeiroErro === '' && $r['resultado'] === 'erro' ? $r['mensagem'] : $primeiroErro;
                $itens[] = [
                    'parcela' => (int) $cobranca['conta_receber_id'],
                    'quem' => $cobranca['aluno'] ?: $cobranca['descricao'],
                    'descricao' => $cobranca['descricao'],
                    'nosso_numero' => formatarNossoNumeroItau((int) $cobranca['nosso_numero']),
                    'vencimento' => $cobranca['data_vencimento'],
                    'valor' => (float) $cobranca['valor'],
                    'resultado' => $r['resultado'],
                    'mensagem' => mb_strimwidth($r['mensagem'], 0, 300, '…', 'UTF-8'),
                ];
                if ($r['resultado'] === 'baixado') {
                    registrarAtividadeSistema('contas_receber', 'baixa', 'Conferência automática de boletos no Itaú: nosso nº '
                        . formatarNossoNumeroItau((int) $cobranca['nosso_numero']) . ' estava pago — ' . $r['mensagem']);
                }
            }
        } finally {
            $espera = null;
        }

        $parou = $conferidos < count($cobrancas);
        $resumo = $conferidos . ' boleto(s) conferido(s)' . ($parou ? ' de ' . count($cobrancas) . ' (parou: o banco não respondeu)' : '')
            . ', ' . $cont['baixado'] . ' estava(m) pago(s) e foi(ram) baixado(s)'
            . ($cont['baixado_banco'] ? ", {$cont['baixado_banco']} baixado(s) no banco sem pagamento (tirado(s) da parcela)" : '')
            . ($cont['atencao'] ? ", {$cont['atencao']} não encontrado(s) no banco" : '') . ($cont['erro'] ? ", {$cont['erro']} com erro" : '') . '.';
        $pdo->prepare('UPDATE contas_bancarias SET conferencia_ultima_resumo = ?, conferencia_ultima_itens = ? WHERE id = ?')
            ->execute([mb_strimwidth($resumo, 0, 255, '…', 'UTF-8'), $itens ? json_encode(array_slice($itens, 0, 300), JSON_UNESCAPED_UNICODE) : null, $conta['id']]);
        registrarAtividadeSistema('rotinas', 'verificacao', "Conferência automática de boletos ({$conta['apelido']}): {$resumo}");

        // Sino só para problema: erro na consulta ou boleto que o banco não achou.
        if ($cont['erro'] || $cont['atencao']) {
            criarNotificacao($pdo, 'pagamento', 'Conferência automática de boletos com erro',
                "{$conta['apelido']}: " . implode(' ', array_filter([
                    $parou ? 'o banco não respondeu e a conferência parou.' : ($cont['erro'] ? "{$cont['erro']} boleto(s) não puderam ser conferidos." : ''),
                    $cont['atencao'] ? "{$cont['atencao']} boleto(s) não encontrado(s) no Itaú." : '',
                    $primeiroErro,
                ])), '/contas_bancarias/listar.php#ultima-conferencia');
        }
        $feitas++;
    }
    return $feitas;
}

