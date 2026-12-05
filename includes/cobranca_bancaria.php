<?php

// Cobrança bancária (boleto / boleto+Pix) das parcelas: monta o pedido,
// reserva o nosso número, guarda o resultado, tarifas e auditoria. A
// conversa com o banco (endereços, formatos, chamadas) fica na integração
// bancária, fora desta pasta (includes/integracao_bancaria.php).

function bancosConhecidos(): array
{
    return [
        '341' => 'Itaú Unibanco',
        '001' => 'Banco do Brasil',
        '237' => 'Bradesco',
        '104' => 'Caixa Econômica Federal',
        '033' => 'Santander',
        '756' => 'Sicoob',
        '748' => 'Sicredi',
        '077' => 'Banco Inter',
        '260' => 'Nubank',
        '336' => 'C6 Bank',
    ];
}

function instrumentosCobranca(): array
{
    return [
        'manual' => 'Manual (só registra a baixa)',
        'boleto' => 'Boleto',
        'boleto_pix' => 'Boleto + Pix (QR Code no boleto)',
    ];
}

/**
 * Qual conta bancária recebe a cobrança desta parcela: a da forma de
 * pagamento prevista, se ela estiver ligada a uma conta; senão, a conta
 * padrão com integração.
 */
function contaBancariaParaCobranca(PDO $pdo, ?int $formaPagamentoId): ?array
{
    if ($formaPagamentoId) {
        $stmt = $pdo->prepare(
            'SELECT cb.* FROM formas_pagamento fp JOIN contas_bancarias cb ON cb.id = fp.conta_bancaria_id
             WHERE fp.id = ? AND cb.ativo = 1'
        );
        $stmt->execute([$formaPagamentoId]);
        $conta = $stmt->fetch();
        if ($conta) {
            return $conta;
        }
    }

    $conta = $pdo->query(
        "SELECT * FROM contas_bancarias WHERE ativo = 1 AND integracao <> 'nenhuma' ORDER BY padrao DESC, id LIMIT 1"
    )->fetch();
    return $conta ?: null;
}

// Parcela vencida sem boleto: o boleto sai com vencimento daqui a tantos
// dias (o banco não registra boleto vencido). A parcela guarda a data
// original — o atraso continua contando nos relatórios.
const DIAS_BOLETO_PARCELA_VENCIDA = 2;

/**
 * Multa e juros do atraso de uma parcela até hoje, pela configuração da
 * conta bancária: multa (% sobre o valor) uma vez só; juros simples pelos
 * dias de atraso (percentual diário, mensal ÷ 30 ou anual ÷ 360).
 * Retorna ['dias' => int, 'multa' => float, 'juros' => float, 'total' => float].
 */
function encargosAtrasoParcela(array $conta, float $valor, string $vencimento, ?string $hoje = null): array
{
    $hoje ??= date('Y-m-d');
    $dias = max(0, (int) round((strtotime($hoje) - strtotime($vencimento)) / 86400));
    if (!$dias) {
        return ['dias' => 0, 'multa' => 0.0, 'juros' => 0.0, 'total' => 0.0];
    }
    $multa = ($conta['multa_tipo'] ?? '03') === '02' ? round($valor * (float) $conta['multa_percentual'] / 100, 2) : 0.0;
    $taxaDia = taxaJurosDiaConta($conta);
    $juros = round($valor * $taxaDia / 100 * $dias, 2);
    return ['dias' => $dias, 'multa' => $multa, 'juros' => $juros, 'total' => round($multa + $juros, 2)];
}

/**
 * Monta a prévia da cobrança de uma parcela de contas a receber: o JSON no
 * formato do Itaú e a lista do que impede (pendencias) ou merece atenção
 * (avisos) antes de enviar. Não reserva nosso número nem grava nada — o
 * número mostrado é o próximo da sequência da conta.
 */
function previaCobrancaItau(PDO $pdo, int $contaReceberId): array
{
    $pendencias = [];
    $avisos = [];

    $stmt = $pdo->prepare(
        'SELECT cr.*, fp.nome AS forma_nome, fp.instrumento AS forma_instrumento
         FROM contas_receber cr
         LEFT JOIN formas_pagamento fp ON fp.id = cr.forma_pagamento_id
         WHERE cr.id = ?'
    );
    $stmt->execute([$contaReceberId]);
    $parcela = $stmt->fetch();
    if (!$parcela) {
        return ['parcela' => null, 'pendencias' => ['Parcela não encontrada.'], 'avisos' => [], 'payload' => null];
    }

    $config = buscarConfiguracoes($pdo);

    // ---- parcela
    if ($parcela['status'] !== 'pendente') {
        $pendencias[] = 'A parcela está "' . contaStatusLabel($parcela['status']) . '" — só parcela pendente pode virar cobrança.';
    }
    if ((float) $parcela['valor'] <= 0) {
        $pendencias[] = 'A parcela não tem valor.';
    }
    $parcela['vencimento_original'] = $parcela['data_vencimento'];
    $parcela['valor_original'] = $parcela['valor'];
    $parcela['encargos'] = null;
    $vencida = $parcela['data_vencimento'] < date('Y-m-d');
    if ($vencida) {
        $parcela['data_vencimento'] = date('Y-m-d', strtotime('+' . DIAS_BOLETO_PARCELA_VENCIDA . ' days'));
        $avisos[] = 'A parcela venceu em ' . formatDate($parcela['vencimento_original']) . ': o boleto vai com vencimento em '
            . formatDate($parcela['data_vencimento']) . ' e sem o desconto por pontualidade.';
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM cobrancas_bancarias WHERE conta_receber_id = ? AND status IN (\'pendente_envio\', \'registrada\')');
    $stmt->execute([$contaReceberId]);
    if ((int) $stmt->fetchColumn() > 0) {
        $pendencias[] = 'Esta parcela já tem uma cobrança gerada no banco.';
    }

    // ---- instrumento
    $instrumento = $parcela['forma_instrumento'] ?? null;
    if ($instrumento === 'pix') {
        $avisos[] = 'A forma de pagamento desta parcela é Pix avulso, que usa outra API do Itaú (Pix Recebimentos). A prévia abaixo é do boleto com Pix (bolecode).';
        $instrumento = 'boleto_pix';
    } elseif (!in_array($instrumento, ['boleto', 'boleto_pix'], true)) {
        $avisos[] = 'A forma de pagamento prevista (' . ($parcela['forma_nome'] ?: 'nenhuma') . ') não gera cobrança no banco. A prévia usa boleto + Pix.';
        $instrumento = 'boleto_pix';
    }

    // ---- conta bancária / beneficiário
    $conta = contaBancariaParaCobranca($pdo, $parcela['forma_pagamento_id'] ? (int) $parcela['forma_pagamento_id'] : null);
    $idBeneficiario = null;
    if (!$conta) {
        $pendencias[] = 'Nenhuma conta bancária com integração cadastrada (Configurações › Contas bancárias).';
    } else {
        if ($conta['integracao'] !== 'itau') {
            $pendencias[] = 'A conta "' . $conta['apelido'] . '" não está com integração Itaú ligada.';
        }
        $idBeneficiario = idBeneficiarioItau($conta);
        if (!$idBeneficiario) {
            $pendencias[] = 'Agência/conta/dígito da conta "' . $conta['apelido'] . '" incompletos — não dá para montar o código do beneficiário.';
        }
        if ((int) $conta['proximo_nosso_numero'] > 99999999) {
            $pendencias[] = 'A sequência de nosso número da conta passou de 8 dígitos.';
        }
        if ($instrumento === 'boleto_pix' && !$conta['chave_pix']) {
            $avisos[] = 'A conta não tem chave Pix cadastrada. Sem ela, o Itaú usa a chave do cadastro do beneficiário; se não houver, o boleto pode sair sem o QR Code do Pix.';
        }
    }

    if (!$config['empresa_cnpj'] || !validarCnpj($config['empresa_cnpj'])) {
        $pendencias[] = 'CNPJ da empresa ausente ou inválido (Configurações › Empresa).';
    }
    if (!$config['empresa_razao_social']) {
        $pendencias[] = 'Razão social da empresa não preenchida (Configurações › Empresa).';
    }

    // ---- pagador (aluno + endereço principal)
    $aluno = null;
    $endereco = null;
    if (!$parcela['aluno_id']) {
        $pendencias[] = 'A parcela não está ligada a um aluno (pagador).';
    } else {
        $stmt = $pdo->prepare('SELECT * FROM alunos WHERE id = ?');
        $stmt->execute([$parcela['aluno_id']]);
        $aluno = $stmt->fetch();

        $stmt = $pdo->prepare('SELECT * FROM aluno_enderecos WHERE aluno_id = ? ORDER BY principal DESC, id LIMIT 1');
        $stmt->execute([$parcela['aluno_id']]);
        $endereco = $stmt->fetch() ?: null;

        if (!$aluno['cpf'] || !validarCpf($aluno['cpf'])) {
            $pendencias[] = 'O aluno ' . $aluno['nome'] . ' está sem CPF válido.';
        }
        if (!$endereco) {
            $pendencias[] = 'O aluno ' . $aluno['nome'] . ' não tem endereço cadastrado.';
        } else {
            $faltando = [];
            foreach (['logradouro' => 'logradouro', 'bairro' => 'bairro', 'cidade' => 'cidade'] as $campo => $rotulo) {
                if (!trim((string) $endereco[$campo])) {
                    $faltando[] = $rotulo;
                }
            }
            if (strlen(apenasDigitos((string) $endereco['cep'])) !== 8) {
                $faltando[] = 'CEP (8 dígitos)';
            }
            if (!preg_match('/^[A-Z]{2}$/', strtoupper((string) $endereco['uf']))) {
                $faltando[] = 'UF';
            }
            if ($faltando) {
                $pendencias[] = 'Endereço do aluno incompleto: ' . implode(', ', $faltando) . '.';
            }
        }
    }

    // ---- desconto por pontualidade (vai ao banco até a data limite).
    // Parcela vencida perdeu o desconto por pontualidade.
    $pontualidade = $vencida ? null : descontoPontualidadeParcela($pdo, $parcela);
    if ($pontualidade) {
        if ($pontualidade['tipo'] !== 'valor') {
            $avisos[] = 'Desconto percentual usa o código 02, que a documentação do Itaú descreve como "percentual (mensal)". Confirme no sandbox se ele é aplicado como percentual simples sobre o título.';
        }
        if ($pontualidade['data_limite'] < date('Y-m-d')) {
            $avisos[] = 'O prazo do desconto por pontualidade (' . formatDate($pontualidade['data_limite']) . ') já passou; o banco pode recusar ou ignorar o desconto.';
        }
    }

    // Taxa de matrícula não tem juros por atraso (a multa, se houver, vale).
    $contaJuros = $conta && (int) $parcela['categoria_id'] === (int) categoriaSistemaId($pdo, 'taxa_matricula')
        ? ['juros_tipo' => '05', 'juros_percentual' => 0] + $conta : $conta;

    // ---- parcela vencida: multa + juros do atraso já entram no valor; ao
    // banco vai só o juros (continua correndo depois do novo vencimento) e a
    // multa isenta — ela já foi cobrada uma vez, aqui.
    if ($vencida && $conta) {
        $encargos = encargosAtrasoParcela($contaJuros, (float) $parcela['valor'], $parcela['vencimento_original']);
        if ($encargos['total'] > 0) {
            $parcela['encargos'] = $encargos;
            $parcela['valor'] = round((float) $parcela['valor'] + $encargos['total'], 2);
            $avisos[] = 'Atraso de ' . $encargos['dias'] . ' dia(s): multa ' . formatMoney($encargos['multa']) . ' + juros ' . formatMoney($encargos['juros'])
                . ' — boleto de ' . formatMoney($parcela['valor']) . '.';
        }
    }

    // ---- payload (montado mesmo com pendências, para dar para conferir)
    $valor = number_format((float) $parcela['valor'], 2, '.', '');

    // Juros e multa: código do Itaú (ver tiposJurosItau / tiposMultaItau) e percentual.
    $juros = ['codigo' => $contaJuros['juros_tipo'] ?? '05', 'percentual' => (float) ($conta['juros_percentual'] ?? 0)];
    // Valor pequeno demais para os juros da conta: o banco recusaria, então
    // este boleto sai sem juros (a multa, se houver, continua).
    if ($juros['codigo'] !== '05' && (float) $valor < valorMinimoBoletoComJuros($conta)) {
        $avisos[] = 'Valor abaixo de ' . formatMoney(valorMinimoBoletoComJuros($conta)) . ': com os juros desta conta, o juro de um dia daria menos de R$ 0,01, que o Itaú não aceita — este boleto sai sem juros por atraso.';
        $juros['codigo'] = '05';
    }
    $multa = ['codigo' => $vencida ? '03' : ($conta['multa_tipo'] ?? '03'), 'percentual' => (float) ($conta['multa_percentual'] ?? 0)];

    // O pedido no formato do Itaú é montado na integração bancária.
    $payload = itauMontarBoleto([
        'conta' => $conta,
        'instrumento' => $instrumento,
        'nosso_numero' => (int) ($conta['proximo_nosso_numero'] ?? 0),
        'valor' => (float) $valor,
        'vencimento' => $parcela['data_vencimento'],
        'pagador' => [
            'nome' => $aluno['nome'] ?? '',
            'cpf' => (string) ($aluno['cpf'] ?? ''),
            'logradouro' => $endereco['logradouro'] ?? '',
            'numero' => $endereco['numero'] ?? '',
            'complemento' => $endereco['complemento'] ?? '',
            'bairro' => $endereco['bairro'] ?? '',
            'cidade' => $endereco['cidade'] ?? '',
            'uf' => $endereco['uf'] ?? '',
            'cep' => (string) ($endereco['cep'] ?? ''),
        ],
        'juros' => $juros,
        'multa' => $multa,
        'desconto' => $pontualidade,
    ]);

    return [
        'parcela' => $parcela,
        'aluno' => $aluno,
        'conta' => $conta,
        'instrumento' => $instrumento,
        'pendencias' => $pendencias,
        'avisos' => $avisos,
        'payload' => $payload,
    ];
}

// ---------------------------------------------------------------------
// API do banco: OAuth 2.0 (client credentials) + certificado (mTLS)
// ---------------------------------------------------------------------

function pastaCertificadosConta(int $contaId): string
{
    $pasta = caminhoStorage('certificados/conta_' . $contaId);
    if (!is_dir($pasta)) {
        @mkdir($pasta, 0700, true);
    }
    return $pasta;
}

/**
 * Valida e grava o par certificado (.crt/.pem) + chave privada (.key) de
 * uma conta. Confere que a chave abre com a senha informada e que pertence
 * ao certificado — um par trocado só daria erro genérico de TLS lá no banco.
 * Retorna ['ok' => bool, 'mensagem' => string, 'validade' => ?string,
 * 'certificado' => caminho, 'chave' => caminho].
 */
function salvarCertificadoApi(int $contaId, string $certificadoTmp, string $chaveTmp, string $senhaChave): array
{
    $certificadoPem = (string) file_get_contents($certificadoTmp);
    $chavePem = (string) file_get_contents($chaveTmp);

    $x509 = @openssl_x509_read($certificadoPem);
    if (!$x509) {
        return ['ok' => false, 'mensagem' => 'O arquivo do certificado não é um certificado válido (formato PEM: .crt ou .pem).'];
    }
    $chavePrivada = @openssl_pkey_get_private($chavePem, $senhaChave !== '' ? $senhaChave : null);
    if (!$chavePrivada) {
        return ['ok' => false, 'mensagem' => 'Não foi possível abrir a chave privada (.key). Confira o arquivo e a senha da chave.'];
    }
    if (!openssl_x509_check_private_key($x509, $chavePrivada)) {
        return ['ok' => false, 'mensagem' => 'A chave privada não pertence a este certificado. Envie o par correto.'];
    }

    $dados = openssl_x509_parse($x509);
    $validade = isset($dados['validTo_time_t']) ? date('Y-m-d', $dados['validTo_time_t']) : null;
    if ($validade && $validade < date('Y-m-d')) {
        return ['ok' => false, 'mensagem' => 'Este certificado venceu em ' . formatDate($validade) . '.'];
    }

    // Confere a gravação: sem isso a conta ficava "instalada" no banco sem
    // os arquivos existirem (pasta storage/ sem permissão no servidor).
    $pasta = pastaCertificadosConta($contaId);
    if ($problema = problemaPastaUpload($pasta)) {
        return ['ok' => false, 'mensagem' => 'Não foi possível guardar o certificado. ' . $problema];
    }
    $caminhoCertificado = $pasta . '/certificado.crt';
    $caminhoChave = $pasta . '/chave.key';
    if (@file_put_contents($caminhoCertificado, $certificadoPem) === false || @file_put_contents($caminhoChave, $chavePem) === false) {
        return ['ok' => false, 'mensagem' => 'Não foi possível gravar os arquivos do certificado em ' . $pasta . '. Confira a permissão da pasta storage/ no servidor.'];
    }
    @chmod($caminhoCertificado, 0600);
    @chmod($caminhoChave, 0600);

    return ['ok' => true, 'mensagem' => '', 'validade' => $validade, 'certificado' => $caminhoCertificado, 'chave' => $caminhoChave];
}

/**
 * O que falta configurar para a conta conseguir falar com a API. Lista
 * vazia = dá para tentar a conexão.
 */
function temCertificadoApi(array $conta): bool
{
    return $conta['api_certificado_arquivo'] && is_file($conta['api_certificado_arquivo'])
        && $conta['api_chave_arquivo'] && is_file($conta['api_chave_arquivo']);
}

function pendenciasApiConta(array $conta): array
{
    $faltando = [];
    if ($conta['integracao'] !== 'itau') {
        $faltando[] = 'integração Itaú desligada';
    }
    if (!$conta['api_client_id']) {
        $faltando[] = 'client_id';
    }
    if (!$conta['api_client_secret_cripto']) {
        $faltando[] = 'client_secret';
    }
    if (!$conta['api_url_token']) {
        $faltando[] = 'URL do token';
    }
    // O sandbox do Itaú autentica só com client_id/secret; o certificado
    // (mTLS) é exigência de produção.
    if ($conta['api_ambiente'] === 'producao' && !temCertificadoApi($conta)) {
        // Marcado como instalado, mas os arquivos não estão no servidor
        // (gravação falhou ou a pasta storage/ foi trocada).
        $faltando[] = $conta['api_certificado_arquivo']
            ? 'certificado e chave — os arquivos não foram encontrados no servidor em ' . dirname($conta['api_certificado_arquivo'])
                . '; confira a permissão da pasta storage/ e envie os dois arquivos de novo'
            : 'certificado e chave (obrigatórios em produção)';
    }
    return $faltando;
}

/**
 * Pede (ou reaproveita do cache) o access_token OAuth 2.0 da conta. O
 * token é guardado cifrado e renovado um minuto antes de expirar, para não
 * pedir um novo a cada boleto.
 * Retorna ['ok' => bool, 'token' => ?string, 'mensagem' => string].
 */
function obterTokenItau(PDO $pdo, array $conta, bool $forcarNovo = false): array
{
    $faltando = pendenciasApiConta($conta);
    if ($faltando) {
        return ['ok' => false, 'token' => null, 'mensagem' => 'Falta configurar: ' . implode(', ', $faltando) . '.'];
    }

    if (!$forcarNovo && $conta['api_token_expira_em'] && strtotime($conta['api_token_expira_em']) > time() + 60) {
        $tokenCache = descriptografar($conta['api_token_cripto']);
        if ($tokenCache) {
            return ['ok' => true, 'token' => $tokenCache, 'escopos' => escoposTokenItau(['access_token' => $tokenCache]), 'mensagem' => 'Token reaproveitado do cache.'];
        }
    }

    $clientSecret = descriptografar($conta['api_client_secret_cripto']);
    if ($clientSecret === null) {
        return ['ok' => false, 'token' => null, 'mensagem' => 'Não foi possível ler o client_secret salvo. Digite-o de novo na conta bancária.'];
    }

    $pedido = itauPedirToken($conta, $clientSecret, contextoItau($pdo, $conta));
    if (!$pedido['ok']) {
        return ['ok' => false, 'token' => null, 'mensagem' => $pedido['mensagem']];
    }
    $json = $pedido['json'];

    $expiraEm = date('Y-m-d H:i:s', time() + max(60, (int) ($json['expires_in'] ?? 300)));
    $stmt = $pdo->prepare('UPDATE contas_bancarias SET api_token_cripto = ?, api_token_expira_em = ? WHERE id = ?');
    $stmt->execute([criptografar($json['access_token']), $expiraEm, $conta['id']]);

    $escopos = escoposTokenItau($json);
    return ['ok' => true, 'token' => $json['access_token'], 'escopos' => $escopos,
        'mensagem' => 'Token obtido, válido até ' . formatDateTime($expiraEm) . '.'
            . ($escopos !== null ? ' Permissões (escopos) da aplicação: ' . ($escopos ?: 'nenhuma') . '.' : '')];
}

/* ---------------- Auditoria das chamadas ao banco ---------------- */

/**
 * Contexto da próxima chamada ao banco (para a auditoria saber a parcela).
 * Sem argumento, só devolve o atual.
 */
function contextoChamadaBanco(?array $novo = null): array
{
    static $contexto = [];
    if ($novo !== null) {
        $contexto = $novo;
    }
    return $contexto;
}

// Esconde segredos e encurta o que é grande demais para ler (imagem do QR).
function mascararParaAuditoria($dados)
{
    if (!is_array($dados)) {
        return $dados;
    }
    foreach ($dados as $chave => $valor) {
        $nome = strtolower((string) $chave);
        if (is_array($valor)) {
            $dados[$chave] = mascararParaAuditoria($valor);
        } elseif (preg_match('/secret|senha|password|access_token|refresh_token/', $nome)) {
            $dados[$chave] = '***';
        } elseif ($nome === 'base64' && is_string($valor) && strlen($valor) > 200) {
            $dados[$chave] = '[imagem do QR Code — ' . strlen($valor) . ' caracteres]';
        }
    }
    return $dados;
}

/**
 * Conferência automática de boletos: para não encher a auditoria com uma
 * linha por boleto em aberto, as chamadas que deram certo ficam em espera
 * e só são gravadas quando o boleto mudou (estava pago ou baixado no banco).
 * Erros são gravados sempre. null = desligado (grava tudo, o normal).
 * Uso: $e = &auditoriaBancoEmEspera(); $e = [] liga; gravarAuditoriaBancoEmEspera()
 * grava o que está em espera; $e = [] descarta; $e = null desliga.
 */
function &auditoriaBancoEmEspera(): ?array
{
    static $espera = null;
    return $espera;
}

// Grava as chamadas em espera (o boleto mudou: vale guardar o que o banco respondeu).
function gravarAuditoriaBancoEmEspera(): void
{
    $espera = &auditoriaBancoEmEspera();
    $chamadas = $espera ?? [];
    $antes = $espera;
    $espera = null;
    foreach ($chamadas as $args) {
        registrarChamadaBanco(...$args);
    }
    $espera = $antes === null ? null : [];
}

/**
 * Grava uma chamada do sistema ao banco: o que foi enviado, o que voltou,
 * quem pediu (usuário do sistema, aluno no portal ou rotina automática) e a
 * parcela (contextoChamadaBanco). Nunca derruba a operação: falhou, só loga.
 */
function registrarChamadaBanco(PDO $pdo, array $conta, string $operacao, string $metodo, string $url, $requisicao,
    ?int $status, $resposta, ?string $correlacao, int $duracaoMs, string $mensagem = ''): void
{
    // Conferência automática: chamada que deu certo fica em espera (ver
    // auditoriaBancoEmEspera); erro grava na hora.
    $espera = &auditoriaBancoEmEspera();
    if ($espera !== null && $status !== null && $status >= 200 && $status < 300) {
        $espera[] = func_get_args();
        return;
    }
    try {
        $usuarioId = function_exists('usuarioLogado') && usuarioLogado() ? usuarioAtualId() : null;
        $alunoId = !$usuarioId && function_exists('alunoLogado') && alunoLogado() ? alunoAtualId() : null;
        $paraTexto = function ($valor) {
            if ($valor === null) {
                return null;
            }
            if ($valor === []) {
                return '{}';
            }
            if (is_string($valor)) {
                $json = json_decode($valor, true);
                $valor = is_array($json) ? $json : $valor;
            }
            return is_array($valor) ? json_encode(mascararParaAuditoria($valor), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : mb_substr($valor, 0, 20000);
        };
        $stmt = $pdo->prepare(
            'INSERT INTO banco_chamadas (conta_bancaria_id, operacao, conta_receber_id, usuario_id, aluno_id, origem, metodo, url, status_http, sucesso,
                                         correlation_id, requisicao, resposta, mensagem, duracao_ms)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $conta['id'] ?? null, $operacao, contextoChamadaBanco()['conta_receber_id'] ?? null, $usuarioId, $alunoId,
            $usuarioId ? 'sistema' : ($alunoId ? 'portal' : 'automatico'), $metodo, mb_substr($url, 0, 255), $status,
            $status !== null && $status >= 200 && $status < 300 ? 1 : 0, $correlacao, $paraTexto($requisicao), $paraTexto($resposta),
            $mensagem !== '' ? mb_strimwidth($mensagem, 0, 255, '…', 'UTF-8') : null, $duracaoMs,
        ]);
    } catch (Throwable $e) {
        error_log('[Auditoria do banco] não gravou a chamada: ' . $e->getMessage());
    }
}

/**
 * Chamadas ao banco de uma conta, para a aba Auditoria. $filtros:
 * data_inicio, data_fim, quem ('u:<id>', 'portal', 'automatico'),
 * operacao, resultado ('ok' / 'erro'), parcela (id da conta a receber).
 * Retorna ['itens', 'total', 'pagina', 'total_paginas'].
 */
function buscarChamadasBanco(PDO $pdo, int $contaId, array $filtros, int $pagina = 1, int $porPagina = 50): array
{
    $condicoes = ['bc.conta_bancaria_id = ?'];
    $parametros = [$contaId];
    if (!empty($filtros['data_inicio'])) {
        $condicoes[] = 'bc.criado_em >= ?';
        $parametros[] = $filtros['data_inicio'] . ' 00:00:00';
    }
    if (!empty($filtros['data_fim'])) {
        $condicoes[] = 'bc.criado_em <= ?';
        $parametros[] = $filtros['data_fim'] . ' 23:59:59';
    }
    $quem = (string) ($filtros['quem'] ?? '');
    if (str_starts_with($quem, 'u:')) {
        $condicoes[] = 'bc.usuario_id = ?';
        $parametros[] = (int) substr($quem, 2);
    } elseif (in_array($quem, ['portal', 'automatico'], true)) {
        $condicoes[] = 'bc.origem = ?';
        $parametros[] = $quem;
    }
    if (!empty($filtros['operacao'])) {
        $condicoes[] = 'bc.operacao = ?';
        $parametros[] = $filtros['operacao'];
    }
    if (($filtros['resultado'] ?? '') === 'ok') {
        $condicoes[] = 'bc.sucesso = 1';
    } elseif (($filtros['resultado'] ?? '') === 'erro') {
        $condicoes[] = 'bc.sucesso = 0';
    }
    if (!empty($filtros['parcela'])) {
        $condicoes[] = 'bc.conta_receber_id = ?';
        $parametros[] = (int) $filtros['parcela'];
    }
    // Busca livre: nome do aluno / descrição da parcela, ou números (CPF,
    // nosso número — que vai na URL das instruções e no corpo do registro).
    $busca = trim((string) ($filtros['busca'] ?? ''));
    if ($busca !== '') {
        $digitos = apenasDigitos($busca);
        $ou = ['ca.nome LIKE ?', 'a.nome LIKE ?', 'cr.descricao LIKE ?'];
        array_push($parametros, '%' . $busca . '%', '%' . $busca . '%', '%' . $busca . '%');
        if (strlen($digitos) >= 3) {
            $ou[] = "REPLACE(REPLACE(ca.cpf, '.', ''), '-', '') LIKE ?";
            $ou[] = 'bc.url LIKE ?';
            $ou[] = 'bc.requisicao LIKE ?';
            array_push($parametros, '%' . $digitos . '%', '%' . $digitos . '%', '%' . $digitos . '%');
        }
        $condicoes[] = '(' . implode(' OR ', $ou) . ')';
    }
    $where = 'WHERE ' . implode(' AND ', $condicoes);
    $juncoes = 'LEFT JOIN usuarios u ON u.id = bc.usuario_id
         LEFT JOIN alunos a ON a.id = bc.aluno_id
         LEFT JOIN contas_receber cr ON cr.id = bc.conta_receber_id
         LEFT JOIN alunos ca ON ca.id = cr.aluno_id';

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM banco_chamadas bc {$juncoes} {$where}");
    $stmt->execute($parametros);
    $total = (int) $stmt->fetchColumn();
    $pagina = max(1, $pagina);
    $offset = ($pagina - 1) * $porPagina;
    $stmt = $pdo->prepare(
        "SELECT bc.*, u.nome AS usuario_nome, a.nome AS aluno_nome, cr.descricao AS parcela_descricao, ca.nome AS parcela_aluno,
                ca.cpf AS parcela_cpf, cr.valor AS parcela_valor, cr.data_vencimento AS parcela_vencimento, cr.status AS parcela_status
         FROM banco_chamadas bc {$juncoes}
         {$where} ORDER BY bc.id DESC LIMIT {$porPagina} OFFSET {$offset}"
    );
    $stmt->execute($parametros);
    $itens = $stmt->fetchAll();

    // Qual boleto cada chamada tocou: o nosso número sai da URL das
    // instruções (/boletos/{id_boleto}/...) ou do corpo do registro.
    $numeros = [];
    foreach ($itens as $i => $item) {
        $itens[$i]['nosso_numero'] = nossoNumeroDaChamadaBanco($item);
        if ($itens[$i]['nosso_numero']) {
            $numeros[] = $itens[$i]['nosso_numero'];
        }
    }
    $boletos = [];
    if ($numeros) {
        $numeros = array_values(array_unique($numeros));
        $stmt = $pdo->prepare('SELECT * FROM cobrancas_bancarias WHERE conta_bancaria_id = ? AND nosso_numero IN (' . implode(',', array_fill(0, count($numeros), '?')) . ')');
        $stmt->execute(array_merge([$contaId], $numeros));
        foreach ($stmt->fetchAll() as $cb) {
            $boletos[(int) $cb['nosso_numero']] = $cb;
        }
    }
    foreach ($itens as $i => $item) {
        $itens[$i]['boleto'] = $item['nosso_numero'] ? ($boletos[$item['nosso_numero']] ?? null) : null;
    }
    return ['itens' => $itens, 'total' => $total, 'pagina' => $pagina, 'total_paginas' => max(1, (int) ceil($total / $porPagina))];
}

// Rótulos das operações na tela de auditoria.
function operacoesChamadaBanco(): array
{
    return [
        'registro_boleto' => 'Emissão de boleto + Pix',
        'validacao_boleto' => 'Validação de boleto (sem registrar)',
        'token' => 'Pedido de token',
        'cadastro_webhook' => 'Cadastro do webhook',
        'consulta_webhook' => 'Consulta do webhook',
        'exclusao_webhook' => 'Exclusão do webhook',
        'consulta_pagamento' => 'Consulta de pagamento',
        'cadastro_webhook_pix' => 'Cadastro do aviso de Pix',
        'consulta_webhook_pix' => 'Consulta do aviso de Pix',
        'exclusao_webhook_pix' => 'Exclusão do aviso de Pix',
        'confirmacao_pix' => 'Confirmação de Pix recebido',
        'baixa_boleto' => 'Baixa (cancelamento) do boleto',
        'consulta_boleto' => 'Consulta do boleto no Itaú',
        'emissao_certificado' => 'Emissão de certificado novo',
        'alteracao_valor' => 'Alteração de valor do boleto',
        'alteracao_vencimento' => 'Alteração de vencimento do boleto',
        'alteracao_desconto' => 'Alteração de desconto do boleto',
        'teste_acesso' => 'Teste de acesso (permissões)',
    ];
}

/**
 * POST do JSON no endpoint de boleto + Pix da conta (itauEnviarBoleto, na
 * integração bancária). Só fala com o banco: não grava nada.
 * Retorna ['ok' => bool, 'status' => int, 'mensagem' => string,
 * 'requisicao' => array, 'resposta' => mixed, 'sem_permissao_pix' => bool].
 */
function enviarBoletoPixItau(PDO $pdo, array $conta, array $payload): array
{
    $envio = itauEnviarBoleto($conta, $payload, contextoItau($pdo, $conta));
    // Tentou o Boleto com Pix: guarda se entrou ou foi barrado (a próxima
    // emissão vai direto pelo caminho certo; ver boletoPixBarradoConta).
    if (($envio['acesso_boleto_pix'] ?? null) !== null) {
        guardarAcessosConta($pdo, (int) $conta['id'], ['boleto_pix' => [
            'liberado' => $envio['acesso_boleto_pix'],
            'status' => $envio['acesso_boleto_pix'] ? 200 : 403,
            'detalhe' => $envio['acesso_boleto_pix'] ? 'Entrou numa emissão.' : 'O Itaú barrou numa emissão (HTTP 403).',
        ]]);
    }
    return $envio;
}

/**
 * Manda a cobrança de uma parcela com "etapa_processo_boleto": "simulacao":
 * o banco valida tudo e responde como se fosse registrar, mas não registra.
 * Aqui também nada é gravado nem o nosso número avança.
 */
function simularCobrancaItau(PDO $pdo, int $contaReceberId): array
{
    contextoChamadaBanco(['conta_receber_id' => $contaReceberId]);
    $previa = previaCobrancaItau($pdo, $contaReceberId);
    $falha = fn (string $mensagem) => ['ok' => false, 'status' => 0, 'mensagem' => $mensagem, 'requisicao' => $previa['payload'] ?? null, 'resposta' => null];

    if (!$previa['parcela']) {
        return $falha('Parcela não encontrada.');
    }
    if ($previa['pendencias']) {
        return $falha('Resolva as pendências da prévia antes de simular.');
    }

    $payload = $previa['payload'];
    $payload['etapa_processo_boleto'] = 'simulacao';
    return enviarBoletoPixItau($pdo, $previa['conta'], $payload);
}

/**
 * Envia o boleto de exemplo da documentação para a conta em sandbox — prova
 * que token, URL e cabeçalhos funcionam de ponta a ponta. Recusa produção:
 * lá o exemplo viraria um boleto registrado de verdade.
 */
function testarExemploSandboxItau(PDO $pdo, array $conta): array
{
    if ($conta['api_ambiente'] !== 'sandbox') {
        return ['ok' => false, 'status' => 0, 'mensagem' => 'O boleto de exemplo só pode ser enviado com a conta em Sandbox.', 'requisicao' => null, 'resposta' => null];
    }
    return enviarBoletoPixItau($pdo, $conta, ITAU_EXEMPLO_SANDBOX);
}

/**
 * Tudo que o boleto impresso e o modal do Pix mostram de uma parcela.
 * Com cobrança registrada no banco, valem a linha digitável, o código de
 * barras e o Pix copia-e-cola que o banco devolveu. Sem registro, a linha e
 * o código de barras são calculados localmente só para o desenho (o banco
 * recusa boleto não registrado) e não há Pix — ele é dinâmico, gerado pelo
 * banco junto com o boleto.
 */
function dadosBoletoParcela(PDO $pdo, int $contaReceberId): ?array
{
    $previa = previaCobrancaItau($pdo, $contaReceberId);
    if (!$previa['parcela']) {
        return null;
    }
    $parcela = $previa['parcela'];
    $conta = $previa['conta'];

    $stmt = $pdo->prepare(
        "SELECT * FROM cobrancas_bancarias WHERE conta_receber_id = ? AND status IN ('registrada', 'paga') ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$contaReceberId]);
    $cobranca = $stmt->fetch() ?: null;
    // Com boleto no banco, valem a data e o valor dele (parcela vencida
    // ganha um boleto com vencimento novo).
    if ($cobranca) {
        $parcela['data_vencimento'] = $cobranca['data_vencimento'];
        $parcela['valor'] = $cobranca['valor'];
    }

    $endereco = null;
    if ($parcela['aluno_id']) {
        $stmt = $pdo->prepare('SELECT * FROM aluno_enderecos WHERE aluno_id = ? ORDER BY principal DESC, id LIMIT 1');
        $stmt->execute([$parcela['aluno_id']]);
        $endereco = $stmt->fetch() ?: null;
    }

    $calculo = null;
    if ($conta) {
        $nossoNumero = $cobranca ? (int) $cobranca['nosso_numero'] : (int) $conta['proximo_nosso_numero'];
        $calculo = calcularBoletoItau(
            $conta['agencia'], $conta['conta'], $conta['itau_carteira'], $nossoNumero,
            $parcela['data_vencimento'], (float) $parcela['valor']
        );
    }

    $pix = $cobranca && pixCopiaEColaValido($cobranca['pix_copia_cola']) ? $cobranca['pix_copia_cola'] : null;

    // Juros e multa que valem neste boleto: os que foram ao banco no registro
    // (ou, na prévia, os que iriam) — não a configuração geral da conta
    // (taxa de matrícula e boleto de valor pequeno vão sem juros).
    $enviado = $cobranca ? json_decode((string) $cobranca['payload'], true) : $previa['payload'];
    $achar = function ($dados, string $chave) use (&$achar) {
        foreach ((array) $dados as $k => $v) {
            if ($k === $chave) {
                return $v;
            }
            if (is_array($v) && ($r = $achar($v, $chave)) !== null) {
                return $r;
            }
        }
        return null;
    };
    $jurosBoleto = $achar($enviado, 'juros');
    $multaBoleto = $achar($enviado, 'multa');

    return [
        'parcela' => $parcela,
        'aluno' => $previa['aluno'],
        'endereco' => $endereco,
        'conta' => $conta,
        'empresa' => buscarConfiguracoes($pdo),
        'registrada' => (bool) $cobranca,
        'cobranca' => $cobranca,
        'linha_digitavel' => $cobranca['linha_digitavel'] ?? ($calculo['linha_digitavel'] ?? null),
        'codigo_barras' => $cobranca['codigo_barras'] ?? ($calculo['codigo_barras'] ?? null),
        'nosso_numero' => $calculo['nosso_numero_formatado'] ?? null,
        'agencia_codigo' => $calculo['agencia_codigo'] ?? null,
        'pix_copia_cola' => $pix,
        'juros' => is_array($jurosBoleto) ? $jurosBoleto : null,
        'multa' => is_array($multaBoleto) ? $multaBoleto : null,
        // Desconto com o prazo já passado não vale mais: nem aparece.
        // (calculado pelo vencimento original da parcela, não pelo do boleto).
        'desconto' => ($descontoParcela = descontoPontualidadeParcela($pdo, array_merge($parcela, ['data_vencimento' => $parcela['vencimento_original'] ?? $parcela['data_vencimento']])))
            && $descontoParcela['data_limite'] >= date('Y-m-d') ? $descontoParcela : null,
        // As pendências são do REGISTRO; depois de registrada não há o que cobrar.
        'pendencias' => $cobranca ? [] : $previa['pendencias'],
    ];
}

// ---------------------------------------------------------------------
// Tarifas do banco: quanto a conta cobra por boleto emitido, pago (liquidado),
// baixado ou alterado (configurado na conta bancária). Cada ocorrência fica
// em banco_tarifas para virar despesa depois.
// ---------------------------------------------------------------------

function tiposTarifaBanco(): array
{
    return ['emissao' => 'Emissão de boleto', 'liquidacao' => 'Liquidação (boleto pago)', 'baixa' => 'Baixa (cancelamento)', 'alteracao' => 'Alteração de boleto'];
}

/** "Tarifa Itaú: liquidação (boleto pago) · nº 00010005 · Mensalidade 3/16" (DRE e fluxo de caixa). */
function descricaoTarifaBanco(array $tarifa): string
{
    return 'Tarifa bancária: ' . mb_strtolower(tiposTarifaBanco()[$tarifa['tipo']] ?? $tarifa['tipo'])
        . (!empty($tarifa['nosso_numero']) ? ' · nº ' . formatarNossoNumeroItau((int) $tarifa['nosso_numero']) : '')
        . (!empty($tarifa['parcela']) ? ' · ' . $tarifa['parcela'] : '');
}

function registrarTarifaBanco(PDO $pdo, ?array $conta, string $tipo, ?int $contaReceberId, ?int $cobrancaId, ?string $data = null): void
{
    $valor = (float) ($conta['tarifa_' . $tipo] ?? 0);
    if (!$conta || $valor <= 0) {
        return;
    }
    try {
        $pdo->prepare('INSERT INTO banco_tarifas (conta_bancaria_id, conta_receber_id, cobranca_id, tipo, valor, data) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$conta['id'], $contaReceberId, $cobrancaId, $tipo, $valor, $data ?? date('Y-m-d')]);
    } catch (Throwable $e) {
        error_log('[Tarifa banco] ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------
// Instruções sobre um boleto já registrado (Cobrança v2):
// PATCH /boletos/{id_boleto}/{baixa|data_vencimento|valor_nominal|desconto}
// id_boleto = agência (4) + conta (7) + DAC (1) + carteira (3) + nosso
// número (8). O banco responde 204 quando aceita.
// ---------------------------------------------------------------------

// Cobrança registrada (no banco e em aberto) da parcela, com a conta dela.
function cobrancaRegistradaParcela(PDO $pdo, int $contaReceberId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT * FROM cobrancas_bancarias WHERE conta_receber_id = ? AND status = 'registrada' ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$contaReceberId]);
    $cobranca = $stmt->fetch();
    if (!$cobranca) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM contas_bancarias WHERE id = ?');
    $stmt->execute([$cobranca['conta_bancaria_id']]);
    $cobranca['conta'] = $stmt->fetch() ?: null;
    return $cobranca;
}

// Instrução (baixa, valor, vencimento...) sobre o boleto registrado da cobrança.
function instrucaoBoletoItau(PDO $pdo, array $cobranca, string $instrucao, array $corpo, string $operacao): array
{
    $conta = $cobranca['conta'];
    if (!$conta) {
        return ['ok' => false, 'status' => 0, 'mensagem' => 'Confira agência, conta e dígito da conta bancária.', 'resposta' => null];
    }
    contextoChamadaBanco(['conta_receber_id' => (int) $cobranca['conta_receber_id']]);
    return itauInstrucaoBoleto($conta, (int) $cobranca['nosso_numero'], $instrucao, $corpo, $operacao, contextoItau($pdo, $conta));
}

/**
 * O que o Itaú tem registrado de um boleto (itauConsultarBoleto). Serve para
 * conferir se uma instrução aceita (204) foi mesmo aplicada.
 * Retorna ['ok' => bool, 'mensagem' => string, 'boleto' => ?array].
 */
function consultarBoletoItau(PDO $pdo, array $conta, int $nossoNumero, ?int $contaReceberId = null): array
{
    if ($contaReceberId) {
        contextoChamadaBanco(['conta_receber_id' => $contaReceberId]);
    }
    return itauConsultarBoleto($conta, $nossoNumero, contextoItau($pdo, $conta));
}

/**
 * Pede ao banco a baixa (cancelamento) do boleto da parcela. Sem boleto
 * registrado não há o que fazer (ok). Aceito: a cobrança fica 'baixada'.
 * Retorna ['ok' => bool, 'mensagem' => string, 'havia_boleto' => bool].
 */
function baixarBoletoBancoItau(PDO $pdo, int $contaReceberId): array
{
    $cobranca = cobrancaRegistradaParcela($pdo, $contaReceberId);
    if (!$cobranca) {
        return ['ok' => true, 'mensagem' => '', 'havia_boleto' => false];
    }
    $resultado = instrucaoBoletoItau($pdo, $cobranca, 'baixa', [], 'baixa_boleto');
    if ($resultado['ok']) {
        $pdo->prepare("UPDATE cobrancas_bancarias SET status = 'baixada', mensagem_erro = NULL WHERE id = ?")->execute([$cobranca['id']]);
        registrarTarifaBanco($pdo, $cobranca['conta'], 'baixa', $contaReceberId, (int) $cobranca['id']);
        return ['ok' => true, 'havia_boleto' => true,
            'mensagem' => $resultado['aguardando_aprovacao'] ? 'Baixa enviada ao banco. ' . AVISO_APROVACAO_ITAU : 'Boleto baixado no banco.'];
    }
    $pdo->prepare('UPDATE cobrancas_bancarias SET mensagem_erro = ? WHERE id = ?')
        ->execute([mb_strimwidth('Baixa: ' . $resultado['mensagem'], 0, 255, '…', 'UTF-8'), $cobranca['id']]);
    return ['ok' => false, 'mensagem' => 'O banco não aceitou a baixa do boleto: ' . $resultado['mensagem'], 'havia_boleto' => true];
}

/**
 * Leva ao boleto registrado as mudanças da parcela. Valor e vencimento vão
 * por instrução (PATCH), uma por vez, parando na primeira recusa; mudam o
 * código de barras, e a linha digitável guardada é recalculada (o cálculo do
 * sistema é o mesmo do Itaú).
 * Desconto: a instrução de desconto do Itaú recusa todos os formatos de
 * corpo testados (e a documentação não traz o dela). Então, mudando o
 * desconto, o boleto antigo é baixado e 'reemitir' volta true: quem chama
 * salva a parcela e registra um boleto novo, já com tudo atualizado.
 * Retorna ['ok' => bool, 'mensagem' => string, 'havia_boleto' => bool, 'reemitir' => bool,
 *          'aceito' => ['valor' => bool, 'vencimento' => bool, 'desconto' => bool]].
 */
function alterarBoletoBancoItau(PDO $pdo, array $antes, array $depois): array
{
    $aceito = ['valor' => false, 'vencimento' => false, 'desconto' => false];
    $cobranca = cobrancaRegistradaParcela($pdo, (int) $antes['id']);
    if (!$cobranca) {
        return ['ok' => true, 'mensagem' => '', 'havia_boleto' => false, 'reemitir' => false, 'aceito' => $aceito];
    }

    // Desconto mudou, ou o valor novo ficou pequeno demais para os juros do
    // boleto (o Itaú recusa a alteração): baixa e emite um boleto novo.
    $semJurosTaxa = (int) ($antes['categoria_id'] ?? 0) === (int) categoriaSistemaId($pdo, 'taxa_matricula'); // taxa de matrícula: boleto sem juros
    $minimoJuros = $cobranca['conta'] && !$semJurosTaxa ? valorMinimoBoletoComJuros($cobranca['conta']) : 0.0;
    $valorAbaixoJuros = $minimoJuros > 0 && round((float) $antes['valor'], 2) !== round((float) $depois['valor'], 2) && (float) $depois['valor'] < $minimoJuros;
    if ($valorAbaixoJuros || blocoDescontoItau(descontoPontualidadeParcela($pdo, $antes)) !== blocoDescontoItau(descontoPontualidadeParcela($pdo, $depois))) {
        $baixa = baixarBoletoBancoItau($pdo, (int) $antes['id']);
        if (!$baixa['ok']) {
            return ['ok' => false, 'havia_boleto' => true, 'reemitir' => false, 'aceito' => $aceito, 'mensagem' => $baixa['mensagem']];
        }
        return ['ok' => true, 'havia_boleto' => true, 'reemitir' => true, 'aguardando_aprovacao' => str_contains($baixa['mensagem'], AVISO_APROVACAO_ITAU),
            'aceito' => ['valor' => true, 'vencimento' => true, 'desconto' => true], 'mensagem' => $baixa['mensagem']];
    }
    // Uma instrução por vez; na primeira recusa, para. O que já foi aceito
    // vale (o banco já mudou) e o código de barras acompanha.
    $instrucoes = [];
    if (round((float) $antes['valor'], 2) !== round((float) $depois['valor'], 2)) {
        $instrucoes['valor'] = ['valor_nominal', ['valor_titulo' => number_format((float) $depois['valor'], 2, '.', '')], 'alteracao_valor'];
    }
    if ($antes['data_vencimento'] !== $depois['data_vencimento']) {
        $instrucoes['vencimento'] = ['data_vencimento', ['data_vencimento' => $depois['data_vencimento']], 'alteracao_vencimento'];
    }

    $recusa = null;
    $aguardando = false;
    foreach ($instrucoes as $campo => [$instrucao, $corpo, $operacao]) {
        $r = instrucaoBoletoItau($pdo, $cobranca, $instrucao, $corpo, $operacao);
        if (!$r['ok']) {
            $recusa = "O banco não aceitou a mudança de {$campo}: " . $r['mensagem'];
            break;
        }
        $aceito[$campo] = true;
        $aguardando = $aguardando || $r['aguardando_aprovacao'];
        registrarTarifaBanco($pdo, $cobranca['conta'], 'alteracao', (int) $antes['id'], (int) $cobranca['id']);
    }

    if ($aceito['valor'] || $aceito['vencimento']) {
        atualizarCodigoBoletoCobranca($pdo, $cobranca,
            $aceito['vencimento'] ? $depois['data_vencimento'] : $antes['data_vencimento'],
            (float) ($aceito['valor'] ? $depois['valor'] : $antes['valor']));
    }
    return ['ok' => $recusa === null, 'havia_boleto' => true, 'reemitir' => false, 'aceito' => $aceito, 'aguardando_aprovacao' => $aguardando,
        'mensagem' => ($recusa ?? 'Boleto alterado também no banco.') . ($aguardando ? ' ' . AVISO_APROVACAO_ITAU : '')];
}

/**
 * Mensalidades da matrícula com boleto registrado no banco que seguem a
 * regra de pontualidade da matrícula (sem desconto próprio) e ainda não
 * venceram: o desconto delas está gravado no boleto e muda com a regra.
 * (Boleto de parcela vencida já foi sem desconto.)
 */
function boletosSeguemPontualidade(PDO $pdo, int $matriculaId): array
{
    $stmt = $pdo->prepare(
        "SELECT cr.* FROM contas_receber cr
         WHERE cr.matricula_id = ? AND cr.status = 'pendente' AND cr.desconto_valor IS NULL AND cr.categoria_id = ? AND cr.data_vencimento >= ?
           AND EXISTS (SELECT 1 FROM cobrancas_bancarias cb WHERE cb.conta_receber_id = cr.id AND cb.status = 'registrada')
         ORDER BY cr.data_vencimento, cr.id"
    );
    $stmt->execute([$matriculaId, categoriaSistemaId($pdo, 'mensalidade'), date('Y-m-d')]);
    return $stmt->fetchAll();
}

/**
 * Leva ao banco a mudança do desconto por pontualidade da matrícula. O Itaú
 * não aceita a instrução de desconto (ver alterarBoletoBancoItau), então
 * cada boleto cujo desconto muda é baixado e emitido de novo, já com a
 * regra nova. $parcelas vem de boletosSeguemPontualidade(); chame depois de
 * gravar a regra nova na matrícula.
 * Retorna ['reemitidos' => int, 'falhas' => string[], 'aguardando' => bool].
 */
function reemitirBoletosPontualidade(PDO $pdo, int $matriculaId, array $parcelas, array $regraAntes, array $regraDepois, ?int $usuarioId): array
{
    regraPontualidadeMatricula($pdo, $matriculaId, true);
    $resultado = ['reemitidos' => 0, 'falhas' => [], 'aguardando' => false];
    foreach ($parcelas as $parcela) {
        if (blocoDescontoItau(descontoPontualidadeParcela($pdo, $parcela, $regraAntes)) === blocoDescontoItau(descontoPontualidadeParcela($pdo, $parcela, $regraDepois))) {
            continue;
        }
        $id = (int) $parcela['id'];
        $baixa = baixarBoletoBancoItau($pdo, $id);
        if (!$baixa['ok']) {
            $resultado['falhas'][] = $parcela['descricao'] . ': ' . $baixa['mensagem'];
            continue;
        }
        $resultado['aguardando'] = $resultado['aguardando'] || str_contains($baixa['mensagem'], AVISO_APROVACAO_ITAU);
        $novo = registrarCobrancaItau($pdo, $id, $usuarioId);
        registrarHistoricoParcela($pdo, $id, 'edicao', 'Desconto por pontualidade da matrícula alterado — boleto baixado e '
            . ($novo['ok'] ? 'emitido de novo' : 'o novo não foi emitido (' . $novo['mensagem'] . ')'));
        if ($novo['ok']) {
            $resultado['reemitidos']++;
        } else {
            $resultado['falhas'][] = $parcela['descricao'] . ': o boleto antigo foi baixado, mas o novo não foi emitido (' . $novo['mensagem'] . ') — clique no ícone do boleto para tentar de novo';
        }
    }
    return $resultado;
}

function atualizarCodigoBoletoCobranca(PDO $pdo, array $cobranca, string $vencimento, float $valor): void
{
    $conta = $cobranca['conta'];
    $calculo = calcularBoletoItau($conta['agencia'], $conta['conta'], $conta['itau_carteira'], (int) $cobranca['nosso_numero'], $vencimento, $valor);
    $pdo->prepare('UPDATE cobrancas_bancarias SET valor = ?, data_vencimento = ?, linha_digitavel = ?, codigo_barras = ? WHERE id = ?')
        ->execute([$valor, $vencimento, apenasDigitos($calculo['linha_digitavel']), apenasDigitos($calculo['codigo_barras']), $cobranca['id']]);
}

/**
 * Boletos de parcelas canceladas pelo sistema (matrícula cancelada, turma
 * concluída, inscrição do portal vencida) recebem a baixa no banco. Roda
 * ao fim da requisição que cancelou (agendarBaixaBoletosCancelados) e
 * repete as que falharam, no máximo uma vez por hora cada.
 */
function baixarBoletosCanceladosNoBanco(PDO $pdo, int $limite = 20): void
{
    $stmt = $pdo->query(
        "SELECT cb.conta_receber_id, cb.mensagem_erro, cr.descricao FROM cobrancas_bancarias cb JOIN contas_receber cr ON cr.id = cb.conta_receber_id
         WHERE cb.status = 'registrada' AND cr.status = 'cancelado'
           AND NOT (COALESCE(cb.mensagem_erro, '') LIKE 'Baixa:%' AND cb.atualizado_em > NOW() - INTERVAL 1 HOUR)
         ORDER BY cb.id LIMIT " . max(1, $limite)
    );
    foreach ($stmt->fetchAll() as $linha) {
        $resultado = baixarBoletoBancoItau($pdo, (int) $linha['conta_receber_id']);
        // Avisa no sino só na primeira falha, não a cada nova tentativa.
        if (!$resultado['ok'] && !str_starts_with((string) $linha['mensagem_erro'], 'Baixa:')) {
            criarNotificacao($pdo, 'pagamento', 'Boleto cancelado não foi baixado no banco',
                $linha['descricao'] . ' — ' . $resultado['mensagem'] . ' O sistema tenta de novo; se continuar, baixe no app do Itaú.',
                '/contas_bancarias/auditoria.php?parcela=' . (int) $linha['conta_receber_id'], (int) $linha['conta_receber_id']);
        }
    }
}

// Agenda a baixa no banco para o fim da requisição (depois do commit e,
// com PHP-FPM, depois de a resposta já ter ido para o navegador).
function agendarBaixaBoletosCancelados(): void
{
    static $agendado = false;
    if ($agendado) {
        return;
    }
    $agendado = true;
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            baixarBoletosCanceladosNoBanco(getDB());
        } catch (Throwable $e) {
            error_log('[Baixa no banco] ' . $e->getMessage());
        }
    });
}

/**
 * Registra de verdade no Itaú o boleto + Pix de uma parcela. Reserva o
 * nosso número primeiro (trava a sequência da conta), grava a cobrança como
 * 'pendente_envio', envia com "efetivacao" e guarda linha digitável,
 * código de barras e Pix copia-e-cola que o banco devolve. Falhou: a
 * cobrança fica como 'erro' com a resposta do banco — o número reservado
 * não é reaproveitado, que é o seguro (o banco pode tê-lo registrado).
 *
 * $dataLimitePagamento: depois dela o banco não aceita mais o pagamento
 * (usado na reserva de vaga do portal, que expira).
 * Retorna ['ok' => bool, 'mensagem' => string, 'cobranca_id' => ?int].
 */
function registrarCobrancaItau(PDO $pdo, int $contaReceberId, ?int $usuarioId, ?string $dataLimitePagamento = null): array
{
    contextoChamadaBanco(['conta_receber_id' => $contaReceberId]);
    $previa = previaCobrancaItau($pdo, $contaReceberId);
    if (!$previa['parcela']) {
        return ['ok' => false, 'mensagem' => 'Parcela não encontrada.', 'cobranca_id' => null];
    }
    if ($previa['pendencias']) {
        return ['ok' => false, 'mensagem' => implode(' ', $previa['pendencias']), 'cobranca_id' => null];
    }
    $conta = $previa['conta'];

    // Token antes de reservar o nosso número: banco fora do ar ou
    // credencial errada não deve consumir número da sequência.
    $token = obterTokenItau($pdo, $conta);
    if (!$token['ok']) {
        return ['ok' => false, 'mensagem' => 'Não foi possível obter o token: ' . $token['mensagem'], 'cobranca_id' => null];
    }
    // Relê a conta com o token recém-guardado, para o envio reaproveitá-lo.
    $stmt = $pdo->prepare('SELECT * FROM contas_bancarias WHERE id = ?');
    $stmt->execute([$conta['id']]);
    $conta = $stmt->fetch() ?: $conta;

    $pdo->beginTransaction();
    try {
        // Trava a parcela e confere de novo: dois cliques (ou duas abas)
        // não podem registrar dois boletos para a mesma parcela.
        $pdo->prepare('SELECT id FROM contas_receber WHERE id = ? FOR UPDATE')->execute([$contaReceberId]);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM cobrancas_bancarias WHERE conta_receber_id = ? AND status IN ('pendente_envio', 'registrada', 'paga')");
        $stmt->execute([$contaReceberId]);
        if ((int) $stmt->fetchColumn() > 0) {
            $pdo->rollBack();
            return ['ok' => false, 'mensagem' => 'Esta parcela já tem uma cobrança gerada no banco.', 'cobranca_id' => null];
        }

        $stmt = $pdo->prepare('SELECT proximo_nosso_numero FROM contas_bancarias WHERE id = ? FOR UPDATE');
        $stmt->execute([$conta['id']]);
        $nossoNumero = (int) $stmt->fetchColumn();
        $pdo->prepare('UPDATE contas_bancarias SET proximo_nosso_numero = proximo_nosso_numero + 1 WHERE id = ?')->execute([$conta['id']]);

        $stmt = $pdo->prepare(
            "INSERT INTO cobrancas_bancarias (conta_receber_id, conta_bancaria_id, instrumento, nosso_numero, valor, data_vencimento, status, usuario_id)
             VALUES (?, ?, ?, ?, ?, ?, 'pendente_envio', ?)"
        );
        $stmt->execute([
            $contaReceberId, $conta['id'], $previa['instrumento'], $nossoNumero,
            $previa['parcela']['valor'], $previa['parcela']['data_vencimento'], $usuarioId,
        ]);
        $cobrancaId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $payload = $previa['payload'];
    $payload['dado_boleto']['dados_individuais_boleto'][0]['numero_nosso_numero'] = formatarNossoNumeroItau($nossoNumero);
    if ($dataLimitePagamento) {
        $payload['dado_boleto']['dados_individuais_boleto'][0]['data_limite_pagamento'] = max($dataLimitePagamento, $previa['parcela']['data_vencimento']);
    }

    $envio = enviarBoletoPixItau($pdo, $conta, $payload);
    $json = fn ($v) => $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if (!$envio['ok']) {
        $detalhe = is_array($envio['resposta']) ? ($envio['resposta']['mensagem'] ?? $envio['resposta']['message'] ?? '') : (string) $envio['resposta'];
        $mensagem = trim($envio['mensagem'] . ' ' . $detalhe);
        $stmt = $pdo->prepare("UPDATE cobrancas_bancarias SET status = 'erro', payload = ?, resposta = ?, mensagem_erro = ? WHERE id = ?");
        $stmt->execute([$json($payload), $json(['status' => $envio['status'], 'corpo' => $envio['resposta']]), mb_strimwidth($mensagem, 0, 255, '…', 'UTF-8'), $cobrancaId]);
        return ['ok' => false, 'mensagem' => $mensagem, 'cobranca_id' => $cobrancaId];
    }

    // A resposta pode vir dentro de "data" (padrão das APIs do Itaú) ou não.
    $resposta = is_array($envio['resposta']) ? ($envio['resposta']['data'] ?? $envio['resposta']) : [];
    $individual = $resposta['dado_boleto']['dados_individuais_boleto'][0] ?? [];
    $linhaDigitavel = $individual['numero_linha_digitavel'] ?? null;
    $codigoBarras = $individual['codigo_barras'] ?? null;
    $pix = $resposta['dados_qrcode']['emv'] ?? null;
    // O aviso de Pix na hora identifica a cobrança pelo txid do QR Code.
    $txid = isset($resposta['dados_qrcode']['txid']) ? mb_substr((string) $resposta['dados_qrcode']['txid'], 0, 35) : null;

    $stmt = $pdo->prepare(
        "UPDATE cobrancas_bancarias SET status = 'registrada', linha_digitavel = ?, codigo_barras = ?, pix_copia_cola = ?, txid = ?, payload = ?, resposta = ?, mensagem_erro = NULL WHERE id = ?"
    );
    $stmt->execute([
        $linhaDigitavel ? apenasDigitos($linhaDigitavel) : null,
        $codigoBarras ? apenasDigitos($codigoBarras) : null,
        $pix, $txid, $json($payload), $json($envio['resposta']), $cobrancaId,
    ]);
    registrarTarifaBanco($pdo, $conta, 'emissao', $contaReceberId, $cobrancaId);

    return [
        'ok' => true,
        'mensagem' => 'Boleto registrado no Itaú (nosso número ' . formatarNossoNumeroItau($nossoNumero) . ').'
            . (!$linhaDigitavel ? ' Atenção: a resposta não trouxe a linha digitável — confira a resposta salva.'
                : ($previa['instrumento'] === 'boleto_pix' && !$pix
                    ? (!empty($envio['sem_permissao_pix'])
                        ? ' Saiu só o boleto, sem Pix: a aplicação do Itaú ainda não tem a permissão do Boleto com Pix (cob.write/cobv.write) — peça a liberação ao banco.'
                        : ' Atenção: o banco não devolveu o Pix — confira a resposta salva.')
                    : '')),
        'cobranca_id' => $cobrancaId,
    ];
}
