<?php

// Categorias que o próprio sistema usa ao gerar lançamentos — buscadas pela
// chave (fixa), nunca pelo nome, que o usuário pode renomear.
function categoriaSistemaId(PDO $pdo, string $chave): ?int
{
    static $cache = [];
    if (!array_key_exists($chave, $cache)) {
        $stmt = $pdo->prepare('SELECT id FROM categorias_financeiras WHERE chave = ?');
        $stmt->execute([$chave]);
        $cache[$chave] = ((int) $stmt->fetchColumn()) ?: null;
    }
    return $cache[$chave];
}

function valorMensalidadeComDesconto(float $valorMensalidade, float $descontoPercentual): float
{
    return round($valorMensalidade * (1 - $descontoPercentual / 100), 2);
}

/**
 * Divide um valor em N parcelas sem perder centavo: todas iguais e a última
 * com a diferença (R$ 1.000 em 3x = 333,33 + 333,33 + 333,34).
 */
function dividirValor(float $total, int $parcelas): array
{
    $parcelas = max(1, $parcelas);
    // Em centavos inteiros, para não errar arredondamento (0,29 * 100 = 28,999...).
    $centavos = (int) round($total * 100);
    $parte = intdiv($centavos, $parcelas);
    $lista = array_fill(0, $parcelas, $parte / 100);
    $lista[$parcelas - 1] = ($centavos - $parte * ($parcelas - 1)) / 100;
    return $lista;
}

// Mensalidade de referência (a que aparece nas telas): total ÷ parcelas.
function mensalidadeDoTotal(float $total, int $parcelas): float
{
    return dividirValor($total, $parcelas)[0];
}

/**
 * Forma de pagamento que não gera boleto/Pix (cartão, dinheiro...): no
 * portal a parcela aparece como "pague na secretaria".
 */
function formaPagaNaSecretaria(PDO $pdo, ?int $formaId): ?string
{
    static $cache = [];
    if (!$formaId) {
        return null;
    }
    if (!array_key_exists($formaId, $cache)) {
        $stmt = $pdo->prepare('SELECT nome, instrumento FROM formas_pagamento WHERE id = ?');
        $stmt->execute([$formaId]);
        $forma = $stmt->fetch();
        $cache[$formaId] = $forma && $forma['instrumento'] === 'manual' ? $forma['nome'] : null;
    }
    return $cache[$formaId];
}

/**
 * O que a forma de pagamento da parcela deixa gerar: Pix (QR Code) e/ou
 * boleto. Pix -> só Pix; Boleto -> só boleto; Boleto + Pix -> os dois;
 * cartão/dinheiro (manual) -> nenhum. Parcela sem forma: os dois (antigas).
 * Retorna ['pix' => bool, 'boleto' => bool, 'nome' => string].
 */
function meiosCobrancaForma(PDO $pdo, ?int $formaId): array
{
    static $cache = [];
    if (!$formaId) {
        return ['pix' => true, 'boleto' => true, 'nome' => ''];
    }
    if (!isset($cache[$formaId])) {
        $stmt = $pdo->prepare('SELECT nome, instrumento FROM formas_pagamento WHERE id = ?');
        $stmt->execute([$formaId]);
        $f = $stmt->fetch() ?: ['nome' => '', 'instrumento' => 'boleto_pix'];
        $cache[$formaId] = [
            'pix' => in_array($f['instrumento'], ['pix', 'boleto_pix'], true),
            'boleto' => in_array($f['instrumento'], ['boleto', 'boleto_pix'], true),
            'nome' => $f['nome'],
        ];
    }
    return $cache[$formaId];
}

// Botões de Pix e boleto da parcela (listas do financeiro, aluno, matrícula):
// apagados quando a forma de pagamento não usa aquele meio.
function botoesCobrancaParcela(PDO $pdo, array $parcela): string
{
    $meios = meiosCobrancaForma($pdo, $parcela['forma_pagamento_id'] ? (int) $parcela['forma_pagamento_id'] : null);
    $id = (int) $parcela['id'];
    $motivo = fn (string $meio) => e('A forma de pagamento desta parcela é ' . $meios['nome'] . ': não gera ' . $meio . '. Para mudar, use o lápis (forma de pagamento).');
    return ($meios['pix']
            ? '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="abrirPix(' . $id . ')" title="Gerar / ver Pix (QR Code e copia e cola)"><i class="bi bi-qr-code"></i></button>'
            : '<span class="btn btn-sm acao-inativa" title="' . $motivo('Pix') . '"><i class="bi bi-qr-code"></i></span>')
        . ' ' . ($meios['boleto']
            ? '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="abrirBoleto(' . $id . ')" title="Gerar / abrir boleto"><i class="bi bi-upc-scan"></i></button>'
            : '<span class="btn btn-sm acao-inativa" title="' . $motivo('boleto') . '"><i class="bi bi-upc-scan"></i></span>');
}

// Formas que o portal consegue cobrar sozinho (boleto e/ou Pix no banco).
function formaCobraOnline(PDO $pdo, ?int $formaId): bool
{
    if (!$formaId) {
        return false;
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM formas_pagamento WHERE id = ? AND instrumento IN ('boleto', 'boleto_pix', 'pix')");
    $stmt->execute([$formaId]);
    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Gera as cobranças de uma matrícula em contas a receber: a taxa de
 * matrícula (se houver, vencendo na data da matrícula, na forma da
 * matrícula) e as mensalidades mês a mês a partir do primeiro vencimento,
 * na forma das mensalidades. Com valor_total, o total (menos a bolsa) é
 * dividido pelas parcelas sem perder centavo. Tudo nasce emitido na data da
 * matrícula, mas o DRE conta cada mensalidade no mês do seu vencimento
 * (ver calcularDRE).
 */
function gerarCobrancasMatricula(PDO $pdo, array $matricula, string $turmaNome, ?int $usuarioId): void
{
    $stmt = $pdo->prepare(
        "INSERT INTO contas_receber
            (aluno_id, matricula_id, categoria_id, descricao, valor, data_emissao, data_vencimento, forma_pagamento_id, status, usuario_id)
         VALUES (?,?,?,?,?,?,?,?,'pendente',?)"
    );

    if ((float) $matricula['taxa_matricula'] > 0) {
        $stmt->execute([
            $matricula['aluno_id'], $matricula['id'], categoriaSistemaId($pdo, 'taxa_matricula'),
            "Taxa de matrícula - {$turmaNome}", $matricula['taxa_matricula'],
            // Vence na data da matrícula, ou no prazo dado pela secretaria.
            $matricula['data_matricula'], $matricula['vencimento_taxa'] ?? $matricula['data_matricula'],
            $matricula['forma_pagamento_id'] ?: null, $usuarioId,
        ]);
    }

    // Turma com início a definir: as mensalidades esperam a liberação.
    if (!empty($matricula['mensalidades_pendentes'])) {
        return;
    }
    gerarMensalidadesMatricula($pdo, $matricula, $turmaNome, $usuarioId);
}

/** Valor de cada mensalidade da matrícula (total menos a bolsa, dividido). */
function valoresMensalidadesMatricula(array $matricula): array
{
    $numParcelas = max(1, (int) $matricula['num_parcelas']);
    if (isset($matricula['valor_total']) && $matricula['valor_total'] !== null) {
        $totalComBolsa = round((float) $matricula['valor_total'] * (1 - (float) $matricula['desconto_percentual'] / 100), 2);
        $valores = dividirValor($totalComBolsa, $numParcelas);
    } else {
        $valores = array_fill(0, $numParcelas, valorMensalidadeComDesconto((float) $matricula['valor_mensalidade'], (float) $matricula['desconto_percentual']));
    }
    return $valores;
}

/** Lança as mensalidades (a partir de primeiro_vencimento, mês a mês). */
function gerarMensalidadesMatricula(PDO $pdo, array $matricula, string $turmaNome, ?int $usuarioId): void
{
    $valores = valoresMensalidadesMatricula($matricula);
    $numParcelas = count($valores);
    if ($valores[0] <= 0) {
        return;
    }
    $stmt = $pdo->prepare(
        "INSERT INTO contas_receber
            (aluno_id, matricula_id, categoria_id, descricao, valor, data_emissao, data_vencimento, forma_pagamento_id, status, usuario_id)
         VALUES (?,?,?,?,?,?,?,?,'pendente',?)"
    );
    $formaMensalidade = ($matricula['forma_mensalidade_id'] ?? null) ?: ($matricula['forma_pagamento_id'] ?: null);
    foreach ($valores as $i => $valor) {
        $stmt->execute([
            $matricula['aluno_id'], $matricula['id'], categoriaSistemaId($pdo, 'mensalidade'),
            "Mensalidade " . ($i + 1) . "/{$numParcelas} - {$turmaNome}", $valor,
            $matricula['data_emissao_mensalidades'] ?? $matricula['data_matricula'], somarMeses($matricula['primeiro_vencimento'], $i),
            $formaMensalidade, $usuarioId,
        ]);
    }
}

/**
 * Turma › Financeiro: lança as mensalidades que ficaram pendentes (turma
 * com início a definir). 1º vencimento escolhido; as demais no mesmo dia dos
 * meses seguintes. Só matrículas que valem (não canceladas) e ainda pendentes.
 * $pontualidade (opcional) = ['tipo', 'valor', 'dias']: troca o desconto por
 * pontualidade antes de lançar (null = mantém o da matrícula).
 * Retorna ['ok' => bool, 'mensagem' => string, 'parcelas' => int].
 */
function liberarMensalidadesMatricula(PDO $pdo, int $matriculaId, string $primeiroVencimento, ?int $usuarioId, ?array $pontualidade = null): array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT m.*, t.nome AS turma_nome, a.nome AS aluno_nome FROM matriculas m JOIN turmas t ON t.id = m.turma_id JOIN alunos a ON a.id = m.aluno_id WHERE m.id = ? FOR UPDATE');
        $stmt->execute([$matriculaId]);
        $m = $stmt->fetch();
        if (!$m || !$m['mensalidades_pendentes'] || in_array($m['status'], ['cancelada', 'concluida'], true)) {
            $pdo->rollBack();
            return ['ok' => false, 'mensagem' => ($m['aluno_nome'] ?? 'Matrícula') . ': não tem mensalidades pendentes.', 'parcelas' => 0];
        }
        if ($pontualidade !== null) {
            $erros = errosDescontoPontualidade($pdo, $m, $pontualidade['tipo'], (float) $pontualidade['valor'], (int) $pontualidade['dias']);
            if ($erros) {
                $pdo->rollBack();
                return ['ok' => false, 'mensagem' => $m['aluno_nome'] . ': ' . implode(' ', $erros), 'parcelas' => 0];
            }
            $pdo->prepare('UPDATE matriculas SET desconto_pontualidade_tipo = ?, desconto_pontualidade_valor = ?, desconto_pontualidade_dias = ? WHERE id = ?')
                ->execute([$pontualidade['tipo'], $pontualidade['valor'], $pontualidade['dias'], $matriculaId]);
        }
        $pdo->prepare('UPDATE matriculas SET primeiro_vencimento = ?, mensalidades_pendentes = 0 WHERE id = ?')->execute([$primeiroVencimento, $matriculaId]);
        $m['primeiro_vencimento'] = $primeiroVencimento;
        $m['data_emissao_mensalidades'] = date('Y-m-d');
        gerarMensalidadesMatricula($pdo, $m, $m['turma_nome'], $usuarioId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $parcelas = count(valoresMensalidadesMatricula($m));
    registrarHistoricoAluno($pdo, (int) $m['aluno_id'], 'financeiro', 'Turma ' . $m['turma_nome'] . ' — mensalidades lançadas (' . $parcelas . 'x, 1º vencimento ' . formatDate($primeiroVencimento) . ')'
        . ($pontualidade !== null ? ' · ' . textoDescontoPontualidade(['desconto_pontualidade_tipo' => $pontualidade['tipo'], 'desconto_pontualidade_valor' => $pontualidade['valor'], 'desconto_pontualidade_dias' => $pontualidade['dias']]) : ''), $matriculaId);
    return ['ok' => true, 'mensagem' => '', 'parcelas' => $parcelas];
}

// Texto curto da regra de pontualidade de uma matrícula, para telas e
// mensagens ("R$ 50,00 por mensalidade, pagando até o vencimento").
/**
 * Confere um desconto por pontualidade para a matrícula: valor, prazo,
 * cupom que não acumula e a alçada de desconto do perfil. [] = pode.
 */
function errosDescontoPontualidade(PDO $pdo, array $matricula, string $tipo, float $valor, int $dias): array
{
    if ($tipo === 'nenhum') {
        return [];
    }
    $erros = [];
    $mensalidadeFinal = valorMensalidadeComDesconto((float) $matricula['valor_mensalidade'], (float) $matricula['desconto_percentual']);
    if ($valor <= 0) {
        $erros[] = 'Informe o valor do desconto (ou escolha "Sem desconto").';
    } elseif ($tipo === 'percentual' && $valor > 100) {
        $erros[] = 'O desconto não pode passar de 100%.';
    } elseif ($tipo === 'valor' && $valor > $mensalidadeFinal) {
        $erros[] = 'O desconto (' . formatMoney($valor) . ') é maior que a mensalidade (' . formatMoney($mensalidadeFinal) . ').';
    }
    if ($dias < 0 || $dias > 31) {
        $erros[] = 'O prazo vai de 0 (até o vencimento) a 31 dias antes.';
    }
    // Cupom que não acumula: a matrícula não ganha outro desconto depois.
    if ($matricula['cupom_id']) {
        $stmt = $pdo->prepare('SELECT codigo, acumula FROM cupons WHERE id = ?');
        $stmt->execute([$matricula['cupom_id']]);
        $cupom = $stmt->fetch();
        if ($cupom && !$cupom['acumula']) {
            $erros[] = 'Esta matrícula usou o cupom ' . $cupom['codigo'] . ', que não acumula com o desconto por pontualidade.';
        }
    }
    $percentual = $tipo === 'percentual' ? $valor : ($mensalidadeFinal > 0 ? $valor / $mensalidadeFinal * 100 : 100);
    if (!$erros && $percentual > usuarioDescontoMax()) {
        $erros[] = 'Este desconto equivale a ' . formatPercent($percentual) . ' da mensalidade; seu perfil pode conceder até ' . formatPercent(usuarioDescontoMax()) . '.';
    }
    return $erros;
}

function textoDescontoPontualidade(array $matricula): string
{
    if (($matricula['desconto_pontualidade_tipo'] ?? 'nenhum') === 'nenhum' || (float) $matricula['desconto_pontualidade_valor'] <= 0) {
        return 'Sem desconto por pontualidade';
    }
    $quanto = $matricula['desconto_pontualidade_tipo'] === 'valor'
        ? formatMoney($matricula['desconto_pontualidade_valor']) . ' por mensalidade'
        : formatPercent($matricula['desconto_pontualidade_valor']) . ' da mensalidade';
    $dias = (int) $matricula['desconto_pontualidade_dias'];
    $ate = $dias > 0 ? "até {$dias} dia(s) antes do vencimento" : 'até o vencimento';
    return "{$quanto}, pagando {$ate}";
}

// Regra de pontualidade gravada na matrícula (guardada durante a
// requisição; $esquecer = true descarta a guardada, depois de alterá-la).
function regraPontualidadeMatricula(PDO $pdo, int $matriculaId, bool $esquecer = false): ?array
{
    static $matriculas = [];
    if ($esquecer) {
        unset($matriculas[$matriculaId]);
        return null;
    }
    if (!array_key_exists($matriculaId, $matriculas)) {
        $stmt = $pdo->prepare('SELECT desconto_pontualidade_tipo, desconto_pontualidade_valor, desconto_pontualidade_dias FROM matriculas WHERE id = ?');
        $stmt->execute([$matriculaId]);
        $matriculas[$matriculaId] = $stmt->fetch() ?: null;
    }
    return $matriculas[$matriculaId];
}

/**
 * Desconto de pontualidade que vale para UMA parcela: quanto desconta, até
 * quando e quanto fica. Null quando não há desconto — a parcela não é
 * mensalidade (taxa de matrícula, lançamento avulso) ou a matrícula não
 * tem a regra.
 */
function descontoPontualidadeParcela(PDO $pdo, array $parcela, ?array $regraMatricula = null): ?array
{
    // Desconto combinado só para esta parcela (modal de edição) vale por
    // cima da regra da matrícula; 0 = esta parcela não tem desconto.
    if (isset($parcela['desconto_valor']) && $parcela['desconto_valor'] !== null) {
        $valor = (float) $parcela['valor'];
        $desconto = min(round((float) $parcela['desconto_valor'], 2), $valor);
        if ($desconto <= 0) {
            return null;
        }
        $dataLimite = $parcela['desconto_ate'] ?: $parcela['data_vencimento'];
        return [
            'tipo' => 'valor',
            'percentual' => null,
            'desconto' => $desconto,
            'valor_com_desconto' => round($valor - $desconto, 2),
            'data_limite' => $dataLimite,
            'texto' => 'Pagando até ' . formatDate($dataLimite) . ', desconto de ' . formatMoney($desconto)
                . ' — pague ' . formatMoney($valor - $desconto) . '.',
        ];
    }

    if (!$parcela['matricula_id'] || (int) $parcela['categoria_id'] !== (int) categoriaSistemaId($pdo, 'mensalidade')) {
        return null;
    }

    // $regraMatricula: a regra a usar no lugar da gravada (para comparar a
    // regra de antes com a nova, ao alterar o desconto da matrícula).
    $regra = $regraMatricula ?? regraPontualidadeMatricula($pdo, (int) $parcela['matricula_id']);
    if (!$regra || $regra['desconto_pontualidade_tipo'] === 'nenhum' || (float) $regra['desconto_pontualidade_valor'] <= 0) {
        return null;
    }

    $valor = (float) $parcela['valor'];
    $desconto = $regra['desconto_pontualidade_tipo'] === 'valor'
        ? min((float) $regra['desconto_pontualidade_valor'], $valor)
        : round($valor * (float) $regra['desconto_pontualidade_valor'] / 100, 2);
    if ($desconto <= 0) {
        return null;
    }

    $dataLimite = date('Y-m-d', strtotime($parcela['data_vencimento'] . ' -' . (int) $regra['desconto_pontualidade_dias'] . ' days'));

    return [
        'tipo' => $regra['desconto_pontualidade_tipo'],
        'percentual' => $regra['desconto_pontualidade_tipo'] === 'percentual' ? (float) $regra['desconto_pontualidade_valor'] : null,
        'desconto' => $desconto,
        'valor_com_desconto' => round($valor - $desconto, 2),
        'data_limite' => $dataLimite,
        'texto' => 'Pagando até ' . formatDate($dataLimite) . ', desconto de ' . formatMoney($desconto)
            . ' — pague ' . formatMoney($valor - $desconto) . '.',
    ];
}

/**
 * Ao cancelar uma matrícula, só deixam de ser cobradas as parcelas que
 * vencem a partir da data do cancelamento. O que já venceu e não foi pago
 * continua sendo dívida do aluno — cancelar não perdoa atraso.
 * Retorna quantas parcelas foram canceladas.
 */
// Parcela paga pelo banco (alias "cr"): boleto/Pix confirmado pelo Itaú.
// Essa baixa não se desfaz — o dinheiro entrou de verdade na conta.
// Parcela com boleto/Pix já enviado ao banco (alias "cr"): valor, vencimento
// e desconto estão gravados no Itaú e não mudam só aqui.
const SQL_BOLETO_NO_BANCO = "EXISTS (SELECT 1 FROM cobrancas_bancarias cbr WHERE cbr.conta_receber_id = cr.id AND cbr.status IN ('registrada', 'pendente_envio'))";

const SQL_BAIXA_PELO_BANCO = "(cr.baixa_origem = 'banco' OR EXISTS (SELECT 1 FROM cobrancas_bancarias cbp WHERE cbp.conta_receber_id = cr.id AND cbp.status = 'paga'))";

/**
 * Dados da parcela para o modal de edição (botão de lápis): os valores
 * atuais, o desconto da regra da matrícula (para mostrar como opção) e se
 * está travada por ter boleto no banco.
 */
function dadosEdicaoParcela(PDO $pdo, array $parcela): array
{
    $regra = descontoPontualidadeParcela($pdo, ['desconto_valor' => null] + $parcela);
    return [
        'id' => (int) $parcela['id'],
        'descricao' => $parcela['descricao'],
        'valor' => (float) $parcela['valor'],
        'vencimento' => $parcela['data_vencimento'],
        'desconto_valor' => $parcela['desconto_valor'] === null ? null : (float) $parcela['desconto_valor'],
        'desconto_ate' => $parcela['desconto_ate'],
        'observacao' => (string) $parcela['observacao'],
        'forma' => $parcela['forma_pagamento_id'] ? (int) $parcela['forma_pagamento_id'] : null,
        'regra' => $regra ? $regra['texto'] : null,
        'regra_valor' => $regra ? (float) $regra['desconto'] : null,
        'regra_ate' => $regra ? $regra['data_limite'] : null,
        'no_banco' => !empty($parcela['boleto_no_banco']),
    ];
}

// Filtro de contas a receber por aluno (alias "a" = alunos): pelo nome,
// sem diferenciar maiúsculas, ou pelos dígitos do CPF.
function filtroBuscaAlunoReceber(string $busca): array
{
    $digitos = preg_replace('/\D/', '', $busca);
    $sql = ' AND (a.nome LIKE ?';
    $params = ['%' . $busca . '%'];
    if (strlen($digitos) >= 3) {
        $sql .= " OR REPLACE(REPLACE(REPLACE(a.cpf, '.', ''), '-', ''), ' ', '') LIKE ?";
        $params[] = '%' . $digitos . '%';
    }
    return [$sql . ')', $params];
}

// Busca do Contas a pagar (aliases da listagem: cp, f, c, t, cu): descrição,
// observação, fornecedor (nome ou dígitos do CPF/CNPJ), categoria e turma/curso.
function filtroBuscaPagar(string $busca): array
{
    $like = '%' . $busca . '%';
    $sql = ' AND (cp.descricao LIKE ? OR cp.observacao LIKE ? OR f.nome LIKE ? OR c.nome LIKE ? OR t.nome LIKE ? OR cu.nome LIKE ?';
    $params = [$like, $like, $like, $like, $like, $like];
    $digitos = preg_replace('/\D/', '', $busca);
    if (strlen($digitos) >= 3) {
        $sql .= " OR REPLACE(REPLACE(REPLACE(f.documento, '.', ''), '-', ''), '/', '') LIKE ?";
        $params[] = '%' . $digitos . '%';
    }
    return [$sql . ')', $params];
}

/** Situações do filtro do Contas a receber (podem ser marcadas várias). */
/** Situações do filtro do Contas a receber. Pendente = ainda não venceu; Vencida = passou do vencimento sem pagar. */
function opcoesStatusReceber(): array
{
    return ['pendente' => 'Pendentes', 'vencido' => 'Vencidas', 'pago' => 'Recebidas', 'cancelado' => 'Canceladas', 'suspenso' => 'Suspensas', 'excluido' => 'Excluídas'];
}

/** Lista das situações marcadas, a partir de "pendente,vencido" ou de um array. */
function listaStatusReceber($valor): array
{
    $itens = is_array($valor) ? $valor : explode(',', (string) $valor);
    return array_values(array_intersect(array_keys(opcoesStatusReceber()), array_map('strval', $itens)));
}

/** Situações do filtro do Contas a pagar. */
function opcoesStatusPagar(): array
{
    return ['pendente' => 'Pendentes', 'vencido' => 'Vencidas', 'pago' => 'Pagas', 'cancelado' => 'Canceladas'];
}

function listaStatusPagar($valor): array
{
    $itens = is_array($valor) ? $valor : explode(',', (string) $valor);
    return array_values(array_intersect(array_keys(opcoesStatusPagar()), array_map('strval', $itens)));
}

/** WHERE das situações marcadas do Contas a pagar (nenhuma = todas). */
function condicaoStatusPagar(array $marcados): string
{
    $condicoes = [
        'pendente' => "(cp.status = 'pendente' AND cp.data_vencimento >= " . sqlCorteAtraso() . ")",
        'vencido' => "(cp.status = 'pendente' AND cp.data_vencimento < " . sqlCorteAtraso() . ")",
        'pago' => "cp.status = 'pago'",
        'cancelado' => "cp.status = 'cancelado'",
    ];
    return $marcados ? ' AND (' . implode(' OR ', array_map(fn ($s) => $condicoes[$s], $marcados)) . ')' : '';
}

/** Texto do filtro: "Todas", "Pendentes" ou "Pendentes + Vencidas". */
function rotuloStatusReceber(array $marcados): string
{
    return $marcados ? implode(' + ', array_map(fn ($s) => opcoesStatusReceber()[$s], $marcados)) : 'Todas';
}

function cancelarCobrancasFuturasMatricula(PDO $pdo, int $matriculaId, string $dataCorte): int
{
    $stmt = $pdo->prepare("SELECT id FROM contas_receber WHERE matricula_id = ? AND status = 'pendente' AND data_vencimento >= ?");
    $stmt->execute([$matriculaId, $dataCorte]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) {
        return 0;
    }
    $pdo->prepare("UPDATE contas_receber SET status = 'cancelado' WHERE id IN (" . implode(',', array_map('intval', $ids)) . ") AND status = 'pendente'")->execute();
    foreach ($ids as $parcelaId) {
        registrarHistoricoParcela($pdo, (int) $parcelaId, 'cancelamento', 'Cancelada junto com a matrícula');
    }
    agendarBaixaBoletosCancelados();
    return count($ids);
}

/**
 * Resumo financeiro de um aluno: o que já pagou, o que está em aberto e,
 * dentro do aberto, o que já venceu (atraso).
 */
function resumoFinanceiroAluno(PDO $pdo, int $alunoId): array
{
    $stmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN status = 'pago' THEN COALESCE(valor_recebido, valor) END), 0) AS pago,
            COALESCE(SUM(CASE WHEN status = 'pendente' THEN valor END), 0) AS em_aberto,
            COALESCE(SUM(CASE WHEN status = 'pendente' AND data_vencimento < " . sqlCorteAtraso() . " THEN valor END), 0) AS vencido,
            COUNT(CASE WHEN status = 'pendente' AND data_vencimento < " . sqlCorteAtraso() . " THEN 1 END) AS parcelas_vencidas
         FROM contas_receber WHERE aluno_id = ?"
    );
    $stmt->execute([$alunoId]);
    $r = $stmt->fetch();

    return [
        'pago' => (float) $r['pago'],
        'em_aberto' => (float) $r['em_aberto'],
        'vencido' => (float) $r['vencido'],
        'parcelas_vencidas' => (int) $r['parcelas_vencidas'],
    ];
}

/**
 * Alunos com parcelas vencidas e não pagas, do maior atraso para o menor.
 * $filtros aceita turma_id e curso_id (0 = todos); quando filtrado, só
 * entram as parcelas daquela turma/curso.
 */
function listarInadimplentes(PDO $pdo, array $filtros = []): array
{
    $where = "cr.status = 'pendente' AND cr.data_vencimento < " . sqlCorteAtraso() . " AND cr.aluno_id IS NOT NULL";
    $params = [];

    if (!empty($filtros['turma_id'])) {
        $where .= ' AND m.turma_id = ?';
        $params[] = (int) $filtros['turma_id'];
    }
    if (!empty($filtros['curso_id'])) {
        $where .= ' AND t.curso_id = ?';
        $params[] = (int) $filtros['curso_id'];
    }

    $stmt = $pdo->prepare(
        "SELECT a.id AS aluno_id, a.nome, a.telefone, a.email,
                COUNT(*) AS parcelas,
                SUM(cr.valor) AS valor_vencido,
                MIN(cr.data_vencimento) AS vencimento_mais_antigo,
                DATEDIFF(CURDATE(), MIN(cr.data_vencimento)) AS dias_atraso,
                GROUP_CONCAT(DISTINCT t.nome ORDER BY t.nome SEPARATOR ', ') AS turmas
         FROM contas_receber cr
         JOIN alunos a ON a.id = cr.aluno_id
         LEFT JOIN matriculas m ON m.id = cr.matricula_id
         LEFT JOIN turmas t ON t.id = m.turma_id
         WHERE {$where}
         GROUP BY a.id, a.nome, a.telefone, a.email
         ORDER BY dias_atraso DESC, valor_vencido DESC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * DRE (regime de competência) do período, agrupado por categoria. Conta o
 * fato gerador, pago ou não (só cancelados ficam de fora):
 * - receita no mês do VENCIMENTO da parcela (o mês da aula/serviço: as
 *   mensalidades são todas emitidas no dia da matrícula, então a emissão
 *   jogaria o curso inteiro no mês da matrícula); parcela já recebida vale
 *   o que entrou (pode ter havido desconto de pontualidade);
 * - despesa no mês da EMISSÃO (o mês a que se refere).
 * Cada linha e cada total trazem também quanto já foi recebido/pago e
 * quanto falta. O dinheiro que de fato entrou/saiu fica no Fluxo de caixa.
 * categoria_id (0 = sem categoria) abre o detalhamento (detalheDRE).
 */
// Linha "Tarifas bancárias" do DRE (não é uma categoria cadastrada).
const ID_DRE_TARIFAS = -1;

function calcularDRE(PDO $pdo, string $dataInicio, string $dataFim): array
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(c.id, 0) AS categoria_id, c.nome AS categoria, COUNT(*) AS quantidade,
                COALESCE(SUM(IF(cr.status = 'pago', COALESCE(cr.valor_recebido, cr.valor), cr.valor)), 0) AS total,
                COALESCE(SUM(IF(cr.status = 'pago', COALESCE(cr.valor_recebido, cr.valor), 0)), 0) AS realizado
         FROM contas_receber cr
         LEFT JOIN categorias_financeiras c ON c.id = cr.categoria_id
         WHERE cr.status <> 'cancelado' AND cr.data_vencimento BETWEEN ? AND ?
         GROUP BY c.id, c.nome
         ORDER BY total DESC"
    );
    $stmt->execute([$dataInicio, $dataFim]);
    $receitasPorCategoria = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT COALESCE(c.id, 0) AS categoria_id, c.nome AS categoria, COUNT(*) AS quantidade,
                COALESCE(SUM(cp.valor), 0) AS total,
                COALESCE(SUM(IF(cp.status = 'pago', cp.valor, 0)), 0) AS realizado
         FROM contas_pagar cp
         LEFT JOIN categorias_financeiras c ON c.id = cp.categoria_id
         WHERE cp.status <> 'cancelado' AND cp.data_emissao BETWEEN ? AND ?
         GROUP BY c.id, c.nome
         ORDER BY total DESC"
    );
    $stmt->execute([$dataInicio, $dataFim]);
    $despesasPorCategoria = $stmt->fetchAll();

    // Tarifas que o banco cobrou (emissão, liquidação, baixa...): o banco
    // debita sozinho, então já contam como pagas. As que alguém lançou à mão
    // em Contas a pagar (conta_pagar_id) já estão na categoria dela.
    $stmt = $pdo->prepare('SELECT COUNT(*) AS quantidade, COALESCE(SUM(valor), 0) AS total FROM banco_tarifas WHERE conta_pagar_id IS NULL AND data BETWEEN ? AND ?');
    $stmt->execute([$dataInicio, $dataFim]);
    $tarifas = $stmt->fetch();
    if ((int) $tarifas['quantidade'] > 0) {
        $despesasPorCategoria[] = ['categoria_id' => ID_DRE_TARIFAS, 'categoria' => 'Tarifas bancárias', 'quantidade' => (int) $tarifas['quantidade'],
            'total' => (float) $tarifas['total'], 'realizado' => (float) $tarifas['total']];
        usort($despesasPorCategoria, fn ($a, $b) => (float) $b['total'] <=> (float) $a['total']);
    }

    $totalReceitas = (float) array_sum(array_column($receitasPorCategoria, 'total'));
    $totalDespesas = (float) array_sum(array_column($despesasPorCategoria, 'total'));
    $recebido = (float) array_sum(array_column($receitasPorCategoria, 'realizado'));
    $pago = (float) array_sum(array_column($despesasPorCategoria, 'realizado'));

    return [
        'receitas_por_categoria' => $receitasPorCategoria,
        'total_receitas' => $totalReceitas,
        'receitas_recebidas' => $recebido,
        'receitas_a_receber' => $totalReceitas - $recebido,
        'despesas_por_categoria' => $despesasPorCategoria,
        'total_despesas' => $totalDespesas,
        'despesas_pagas' => $pago,
        'despesas_a_pagar' => $totalDespesas - $pago,
        'resultado_liquido' => $totalReceitas - $totalDespesas,
    ];
}

/**
 * Lançamentos por trás de uma linha do DRE, com as mesmas regras de
 * calcularDRE (pagos ou não). $tipo: receita ou despesa; $id: categoria
 * (0 = sem categoria). Cada linha: data, descricao, quem, valor, situacao.
 */
function detalheDRE(PDO $pdo, string $tipo, int $id, string $dataInicio, string $dataFim): array
{
    $categoria = $id ? 'c.id = ?' : 'c.id IS NULL';
    $params = $id ? [$dataInicio, $dataFim, $id] : [$dataInicio, $dataFim];
    $hoje = date('Y-m-d');
    if ($tipo === 'despesa' && $id === ID_DRE_TARIFAS) {
        $stmt = $pdo->prepare(
            "SELECT bt.id, bt.data, bt.tipo, bt.valor, cb.nosso_numero, cr.descricao AS parcela, a.nome AS aluno, ct.apelido AS conta
             FROM banco_tarifas bt
             JOIN contas_bancarias ct ON ct.id = bt.conta_bancaria_id
             LEFT JOIN cobrancas_bancarias cb ON cb.id = bt.cobranca_id
             LEFT JOIN contas_receber cr ON cr.id = bt.conta_receber_id
             LEFT JOIN alunos a ON a.id = cr.aluno_id
             WHERE bt.conta_pagar_id IS NULL AND bt.data BETWEEN ? AND ?
             ORDER BY bt.data, bt.id"
        );
        $stmt->execute([$dataInicio, $dataFim]);
        return array_map(fn ($l) => ['id' => (int) $l['id'], 'data' => $l['data'],
            'descricao' => descricaoTarifaBanco($l), 'quem' => (string) ($l['aluno'] ?: $l['conta']), 'valor' => (float) $l['valor'], 'pago' => true,
            'situacao' => 'Debitada pelo banco'], $stmt->fetchAll());
    }
    if ($tipo === 'despesa') {
        $stmt = $pdo->prepare(
            "SELECT cp.id, cp.data_emissao AS data, cp.descricao, f.nome AS quem, t.nome AS turma, cp.valor, cp.status, cp.data_pagamento, cp.data_vencimento
             FROM contas_pagar cp
             LEFT JOIN categorias_financeiras c ON c.id = cp.categoria_id
             LEFT JOIN fornecedores f ON f.id = cp.fornecedor_id
             LEFT JOIN turmas t ON t.id = cp.turma_id
             WHERE cp.status <> 'cancelado' AND cp.data_emissao BETWEEN ? AND ? AND $categoria
             ORDER BY cp.data_emissao, cp.id"
        );
        $stmt->execute($params);
        return array_map(fn ($l) => ['id' => (int) $l['id'], 'data' => $l['data'], 'descricao' => $l['descricao'] . ($l['turma'] ? ' (' . $l['turma'] . ')' : ''),
            'quem' => (string) $l['quem'], 'valor' => (float) $l['valor'], 'pago' => $l['status'] === 'pago',
            'situacao' => $l['status'] === 'pago' ? 'Pago em ' . formatDate($l['data_pagamento']) : (vencimentoEmAtraso($l['data_vencimento']) ? 'Vencido em ' . formatDate($l['data_vencimento']) : 'A pagar até ' . formatDate($l['data_vencimento']))],
            $stmt->fetchAll());
    }
    $stmt = $pdo->prepare(
        "SELECT cr.id, cr.data_vencimento AS data, cr.descricao, a.nome AS quem, cr.status, cr.data_recebimento,
                IF(cr.status = 'pago', COALESCE(cr.valor_recebido, cr.valor), cr.valor) AS valor
         FROM contas_receber cr
         LEFT JOIN categorias_financeiras c ON c.id = cr.categoria_id
         LEFT JOIN alunos a ON a.id = cr.aluno_id
         WHERE cr.status <> 'cancelado' AND cr.data_vencimento BETWEEN ? AND ? AND $categoria
         ORDER BY cr.data_vencimento, a.nome"
    );
    $stmt->execute($params);
    return array_map(fn ($l) => ['id' => (int) $l['id'], 'data' => $l['data'], 'descricao' => $l['descricao'], 'quem' => (string) $l['quem'], 'valor' => (float) $l['valor'],
        'pago' => $l['status'] === 'pago',
        'situacao' => $l['status'] === 'pago' ? 'Recebido em ' . formatDate($l['data_recebimento']) : ($l['data'] < $hoje ? 'Vencido' : 'A receber')],
        $stmt->fetchAll());
}

/**
 * Fluxo de caixa (regime de caixa): só o que realmente entrou/saiu do caixa
 * (contas a receber/pagar já baixadas, pela data de recebimento/pagamento,
 * e as tarifas que o banco debitou), em ordem cronológica e com saldo
 * acumulado — como um extrato de conta corrente. Diferente do DRE (regime
 * de competência), que conta pelo mês a que o lançamento se refere.
 *
 * Saldo informado (Configurações: caixa_saldo_data/valor): o caixa parte
 * desse valor no fim daquele dia e tudo o que veio antes é ignorado — a
 * empresa começou a usar o sistema com lançamentos antigos incompletos.
 *
 * $dataInicio/$dataFim vazios = sem limite naquele lado (todo o período).
 */
function calcularFluxoCaixa(PDO $pdo, string $dataInicio, string $dataFim): array
{
    $config = buscarConfiguracoes($pdo);
    $saldoInformado = !empty($config['caixa_saldo_data'])
        ? ['data' => $config['caixa_saldo_data'], 'valor' => (float) $config['caixa_saldo_valor']]
        : null;

    // Movimentos de [$de, $ate] (null = sem limite), já no formato da tela.
    $movimentosEntre = function (?string $de, ?string $ate) use ($pdo): array {
        // " AND campo >= ? AND campo <= ?" com os parâmetros, só dos lados que têm limite.
        $faixa = function (string $campo, array &$params) use ($de, $ate): string {
            $sql = '';
            if ($de !== null) {
                $sql .= " AND {$campo} >= ?";
                $params[] = $de;
            }
            if ($ate !== null) {
                $sql .= " AND {$campo} <= ?";
                $params[] = $ate;
            }
            return $sql;
        };
        $movimentos = [];

        $params = [];
        $cond = $faixa('cr.data_recebimento', $params);
        $stmt = $pdo->prepare(
            "SELECT cr.data_recebimento AS data, cr.descricao, COALESCE(cr.valor_recebido, cr.valor) AS valor, cr.criado_em,
                    COALESCE(a.nome, c.nome, '-') AS origem
             FROM contas_receber cr
             LEFT JOIN alunos a ON a.id = cr.aluno_id
             LEFT JOIN categorias_financeiras c ON c.id = cr.categoria_id
             WHERE cr.status = 'pago' AND cr.data_recebimento IS NOT NULL{$cond}"
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $m) {
            $movimentos[] = ['data' => $m['data'], 'tipo' => 'entrada', 'descricao' => $m['descricao'], 'origem' => $m['origem'], 'valor' => (float) $m['valor'], 'criado_em' => $m['criado_em']];
        }

        $params = [];
        $cond = $faixa('cp.data_pagamento', $params);
        $stmt = $pdo->prepare(
            "SELECT cp.data_pagamento AS data, cp.descricao, cp.valor, cp.criado_em,
                    COALESCE(f.nome, c.nome, '-') AS origem
             FROM contas_pagar cp
             LEFT JOIN fornecedores f ON f.id = cp.fornecedor_id
             LEFT JOIN categorias_financeiras c ON c.id = cp.categoria_id
             WHERE cp.status = 'pago' AND cp.data_pagamento IS NOT NULL{$cond}"
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $m) {
            $movimentos[] = ['data' => $m['data'], 'tipo' => 'saida', 'descricao' => $m['descricao'], 'origem' => $m['origem'], 'valor' => (float) $m['valor'], 'criado_em' => $m['criado_em']];
        }

        // Tarifas do banco (as lançadas à mão em Contas a pagar já entraram acima).
        $params = [];
        $cond = $faixa('bt.data', $params);
        $stmt = $pdo->prepare(
            "SELECT bt.data, bt.tipo, bt.valor, bt.criado_em, cb.nosso_numero, cr.descricao AS parcela, ct.apelido AS conta
             FROM banco_tarifas bt
             JOIN contas_bancarias ct ON ct.id = bt.conta_bancaria_id
             LEFT JOIN cobrancas_bancarias cb ON cb.id = bt.cobranca_id
             LEFT JOIN contas_receber cr ON cr.id = bt.conta_receber_id
             WHERE bt.conta_pagar_id IS NULL{$cond}"
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $m) {
            $movimentos[] = ['data' => $m['data'], 'tipo' => 'saida', 'descricao' => descricaoTarifaBanco($m), 'origem' => $m['conta'], 'valor' => (float) $m['valor'], 'criado_em' => $m['criado_em'], 'tarifa' => true];
        }
        return $movimentos;
    };
    $liquido = fn (array $movs) => array_sum(array_map(fn ($m) => $m['tipo'] === 'entrada' ? $m['valor'] : -$m['valor'], $movs));
    $diaSeguinte = fn (string $d) => date('Y-m-d', strtotime($d . ' +1 day'));
    $diaAnterior = fn (string $d) => date('Y-m-d', strtotime($d . ' -1 day'));

    // Onde o extrato começa de fato: com saldo informado, nunca antes do dia
    // seguinte a ele. Saldo inicial = o que tinha no caixa antes desse começo.
    $inicio = $dataInicio !== '' ? $dataInicio : null;
    if ($saldoInformado) {
        $aPartir = $diaSeguinte($saldoInformado['data']);
        if ($inicio === null || $inicio < $aPartir) {
            $inicio = $aPartir;
        }
        $saldoInicial = $saldoInformado['valor'] + ($inicio > $aPartir ? $liquido($movimentosEntre($aPartir, $diaAnterior($inicio))) : 0.0);
    } else {
        $saldoInicial = $inicio !== null ? $liquido($movimentosEntre(null, $diaAnterior($inicio))) : 0.0;
    }

    $movimentos = ($dataFim !== '' && $inicio !== null && $dataFim < $inicio) ? [] : $movimentosEntre($inicio, $dataFim !== '' ? $dataFim : null);
    usort($movimentos, fn ($a, $b) => [$a['data'], $a['criado_em']] <=> [$b['data'], $b['criado_em']]);

    $saldo = $saldoInicial;
    foreach ($movimentos as &$mov) {
        $saldo += $mov['tipo'] === 'entrada' ? $mov['valor'] : -$mov['valor'];
        $mov['saldo'] = $saldo;
    }
    unset($mov);

    $entradas = array_filter($movimentos, fn ($m) => $m['tipo'] === 'entrada');
    $saidas = array_filter($movimentos, fn ($m) => $m['tipo'] === 'saida');
    return [
        'saldo_inicial' => $saldoInicial,
        'inicio_efetivo' => $inicio,
        'saldo_informado' => $saldoInformado,
        'movimentos' => $movimentos,
        'total_entradas' => array_sum(array_column($entradas, 'valor')),
        'total_saidas' => array_sum(array_column($saidas, 'valor')),
        'total_tarifas' => array_sum(array_column(array_filter($saidas, fn ($m) => !empty($m['tarifa'])), 'valor')),
        'saldo_final' => $saldo,
    ];
}

/**
 * Relatório de recebimentos: parcelas baixadas (status pago) por data em
 * que o dinheiro entrou, com o valor efetivamente recebido. Filtros:
 * data_inicio/data_fim (vazios = sem limite), forma_pagamento_id (número,
 * 'sem' = baixas sem forma informada, vazio = todas) e busca (descrição ou
 * nome do aluno). $pagina null = sem paginação (impressão).
 */
function buscarRecebimentos(PDO $pdo, array $filtros, ?int $pagina = 1, int $porPagina = 50): array
{
    $condicoes = ["cr.status = 'pago'", 'cr.data_recebimento IS NOT NULL'];
    $parametros = [];
    if (!empty($filtros['data_inicio'])) {
        $condicoes[] = 'cr.data_recebimento >= ?';
        $parametros[] = $filtros['data_inicio'];
    }
    if (!empty($filtros['data_fim'])) {
        $condicoes[] = 'cr.data_recebimento <= ?';
        $parametros[] = $filtros['data_fim'];
    }
    if (($filtros['forma_pagamento_id'] ?? '') === 'sem') {
        $condicoes[] = 'cr.forma_pagamento_id IS NULL';
    } elseif ((int) ($filtros['forma_pagamento_id'] ?? 0) > 0) {
        $condicoes[] = 'cr.forma_pagamento_id = ?';
        $parametros[] = (int) $filtros['forma_pagamento_id'];
    }
    if (!empty($filtros['busca'])) {
        $condicoes[] = '(cr.descricao LIKE ? OR a.nome LIKE ?)';
        $parametros[] = '%' . $filtros['busca'] . '%';
        $parametros[] = '%' . $filtros['busca'] . '%';
    }
    $from = 'FROM contas_receber cr
             LEFT JOIN alunos a ON a.id = cr.aluno_id
             LEFT JOIN formas_pagamento fp ON fp.id = cr.forma_pagamento_id
             WHERE ' . implode(' AND ', $condicoes);

    // Totais sempre do filtro inteiro, não só da página.
    $stmt = $pdo->prepare("SELECT COALESCE(fp.nome, 'Não informada') AS forma, COUNT(*) AS quantidade, SUM(COALESCE(cr.valor_recebido, cr.valor)) AS total
                           {$from} GROUP BY fp.id, fp.nome ORDER BY total DESC");
    $stmt->execute($parametros);
    $porForma = $stmt->fetchAll();
    $quantidade = (int) array_sum(array_column($porForma, 'quantidade'));
    $total = (float) array_sum(array_column($porForma, 'total'));

    $limite = '';
    if ($pagina !== null) {
        $totalPaginas = max(1, (int) ceil($quantidade / $porPagina));
        $pagina = min(max(1, $pagina), $totalPaginas);
        $limite = 'LIMIT ' . $porPagina . ' OFFSET ' . (($pagina - 1) * $porPagina);
    }

    $stmt = $pdo->prepare(
        "SELECT cr.id, cr.descricao, cr.aluno_id, cr.data_recebimento, cr.valor, COALESCE(cr.valor_recebido, cr.valor) AS valor_recebido,
                a.nome AS aluno_nome, COALESCE(fp.nome, 'Não informada') AS forma_nome
         {$from} ORDER BY cr.data_recebimento, cr.id {$limite}"
    );
    $stmt->execute($parametros);

    return [
        'itens' => $stmt->fetchAll(),
        'quantidade' => $quantidade,
        'total' => $total,
        'por_forma' => $porForma,
        'pagina' => $pagina,
        'total_paginas' => $pagina !== null ? $totalPaginas : 1,
    ];
}

/**
 * Resultado financeiro por turma: o que entrou e vai entrar (parcelas das
 * matrículas da turma) contra o que ela custou (contas a pagar ligadas a
 * ela). Canceladas ficam de fora. Parcela paga conta pelo valor recebido.
 * $filtros: situacao ('aberta' = aceita matrícula, 'concluida', 'cancelada'
 * ou vazio), curso_id, busca (nome da turma/curso), turma_id.
 */
function resultadoTurmas(PDO $pdo, array $filtros = []): array
{
    $where = '1=1';
    $params = [];
    if (($filtros['situacao'] ?? '') === 'aberta') {
        $where .= " AND s.comportamento IN ('aberta', 'em_andamento')";
    } elseif (in_array($filtros['situacao'] ?? '', ['concluida', 'cancelada'], true)) {
        $where .= ' AND s.comportamento = ?';
        $params[] = $filtros['situacao'];
    }
    if (!empty($filtros['curso_id'])) {
        $where .= ' AND t.curso_id = ?';
        $params[] = (int) $filtros['curso_id'];
    }
    if (($filtros['busca'] ?? '') !== '') {
        $where .= ' AND (t.nome LIKE ? OR c.nome LIKE ?)';
        array_push($params, '%' . $filtros['busca'] . '%', '%' . $filtros['busca'] . '%');
    }
    if (!empty($filtros['turma_id'])) {
        $where .= ' AND t.id = ?';
        $params[] = (int) $filtros['turma_id'];
    }

    $stmt = $pdo->prepare(
        "SELECT t.*, c.nome AS curso_nome, s.nome AS situacao_nome, s.cor AS situacao_cor, s.comportamento,
                (SELECT COUNT(*) FROM matriculas m WHERE m.turma_id = t.id AND m.status IN ('ativa', 'concluida')) AS alunos,
                COALESCE(r.recebido, 0) AS recebido, COALESCE(r.a_receber, 0) AS a_receber, COALESCE(r.em_atraso, 0) AS em_atraso,
                COALESCE(d.pago, 0) AS despesa_paga, COALESCE(d.a_pagar, 0) AS despesa_a_pagar
         FROM turmas t
         JOIN cursos c ON c.id = t.curso_id
         JOIN situacoes_turma s ON s.id = t.situacao_id
         LEFT JOIN (
             SELECT m.turma_id,
                    SUM(CASE WHEN cr.status = 'pago' THEN COALESCE(cr.valor_recebido, cr.valor) ELSE 0 END) AS recebido,
                    SUM(CASE WHEN cr.status = 'pendente' THEN cr.valor ELSE 0 END) AS a_receber,
                    SUM(CASE WHEN cr.status = 'pendente' AND cr.data_vencimento < " . sqlCorteAtraso() . " THEN cr.valor ELSE 0 END) AS em_atraso
             FROM contas_receber cr JOIN matriculas m ON m.id = cr.matricula_id
             GROUP BY m.turma_id
         ) r ON r.turma_id = t.id
         LEFT JOIN (
             SELECT turma_id,
                    SUM(CASE WHEN status = 'pago' THEN valor ELSE 0 END) AS pago,
                    SUM(CASE WHEN status = 'pendente' THEN valor ELSE 0 END) AS a_pagar
             FROM contas_pagar WHERE turma_id IS NOT NULL
             GROUP BY turma_id
         ) d ON d.turma_id = t.id
         WHERE {$where}
         ORDER BY t.data_inicio IS NULL, t.data_inicio DESC, c.nome, t.nome"
    );
    $stmt->execute($params);
    $turmas = $stmt->fetchAll();
    foreach ($turmas as &$t) {
        $t['receita_total'] = (float) $t['recebido'] + (float) $t['a_receber'];
        $t['despesa_total'] = (float) $t['despesa_paga'] + (float) $t['despesa_a_pagar'];
        // Previsto: tudo o que a turma deve render menos tudo o que custa.
        // Realizado: o que já entrou menos o que já saiu do caixa.
        $t['resultado_previsto'] = $t['receita_total'] - $t['despesa_total'];
        $t['resultado_realizado'] = (float) $t['recebido'] - (float) $t['despesa_paga'];
        $t['custo_por_aluno'] = (int) $t['alunos'] > 0 ? $t['despesa_total'] / (int) $t['alunos'] : null;
    }
    unset($t);
    return $turmas;
}

/**
 * Lançamentos de contas a receber pelos filtros da tela (status,
 * data_inicio/data_fim do vencimento, busca por aluno). Usada pela lista e
 * pela impressão, para as duas mostrarem a mesma coisa.
 */
function buscarContasReceber(PDO $pdo, array $filtros): array
{
    $params = [];
    // Situações marcadas (várias = qualquer uma delas). Nenhuma = todas,
    // menos as excluídas (já tinham passado pelo banco), que só aparecem
    // quando marcadas.
    $condicoesStatus = [
        'pendente' => "cr.status = 'pendente' AND cr.data_vencimento >= " . sqlCorteAtraso(),
        'vencido' => "cr.status = 'pendente' AND cr.data_vencimento < " . sqlCorteAtraso(),
        'pago' => "cr.status = 'pago'",
        'cancelado' => "cr.status = 'cancelado' AND cr.suspensa_trancamento = 0",
        'suspenso' => "cr.status = 'cancelado' AND cr.suspensa_trancamento = 1",
    ];
    $marcados = listaStatusReceber($filtros['status'] ?? '');
    $partes = [];
    foreach ($marcados as $st) {
        $partes[] = $st === 'excluido' ? 'cr.excluido_em IS NOT NULL' : '(cr.excluido_em IS NULL AND ' . $condicoesStatus[$st] . ')';
    }
    $where = $partes ? '(' . implode(' OR ', $partes) . ')' : 'cr.excluido_em IS NULL';
    // Período pelo vencimento (padrão) ou pela data em que foi pago (só as recebidas têm).
    $campoData = ($filtros['data_tipo'] ?? '') === 'pagamento' ? 'cr.data_recebimento' : 'cr.data_vencimento';
    if (($filtros['data_inicio'] ?? '') !== '') {
        $where .= " AND $campoData >= ?";
        $params[] = $filtros['data_inicio'];
    }
    if (($filtros['data_fim'] ?? '') !== '') {
        $where .= " AND $campoData <= ?";
        $params[] = $filtros['data_fim'];
    }
    // Situação do boleto: pela última cobrança da parcela no banco.
    $ultimaCobranca = '(SELECT cbf.status FROM cobrancas_bancarias cbf WHERE cbf.conta_receber_id = cr.id ORDER BY cbf.id DESC LIMIT 1)';
    $where .= match ($filtros['boleto'] ?? '') {
        'enviado' => " AND {$ultimaCobranca} IN ('pendente_envio', 'registrada', 'paga')",
        'erro' => " AND {$ultimaCobranca} = 'erro'",
        'nao_enviado' => " AND COALESCE({$ultimaCobranca}, 'baixada') = 'baixada'",
        default => '',
    };
    if (($filtros['busca'] ?? '') !== '') {
        [$sqlBusca, $paramsBusca] = filtroBuscaAlunoReceber($filtros['busca']);
        $where .= $sqlBusca;
        array_push($params, ...$paramsBusca);
    }
    $stmt = $pdo->prepare(
        "SELECT cr.*, a.nome AS aluno_nome, c.nome AS categoria_nome, c.chave AS categoria_chave,
                t.nome AS turma_nome, cu.nome AS curso_nome, " . SQL_BAIXA_PELO_BANCO . " AS pago_pelo_banco, " . SQL_BOLETO_NO_BANCO . " AS boleto_no_banco,
                EXISTS (SELECT 1 FROM cobrancas_bancarias cbx WHERE cbx.conta_receber_id = cr.id) AS passou_pelo_banco
         FROM contas_receber cr
         LEFT JOIN alunos a ON a.id = cr.aluno_id
         LEFT JOIN categorias_financeiras c ON c.id = cr.categoria_id
         LEFT JOIN matriculas m ON m.id = cr.matricula_id
         LEFT JOIN turmas t ON t.id = m.turma_id
         LEFT JOIN cursos cu ON cu.id = t.curso_id
         WHERE {$where}
         ORDER BY cr.data_vencimento ASC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// Colunas que dá para ordenar nas listas (ver includes/listagem.php).
function colunasListaReceber(): array
{
    return [
        'descricao' => 'descricao',
        'aluno' => fn ($c) => $c['aluno_nome'] ?: $c['categoria_nome'],
        'turma' => fn ($c) => $c['turma_nome'] ? $c['curso_nome'] . ' · ' . $c['turma_nome'] : null,
        'vencimento' => 'data_vencimento',
        'valor' => 'valor',
        'pago_em' => fn ($c) => $c['status'] === 'pago' ? $c['data_recebimento'] : null,
        'valor_pago' => fn ($c) => $c['status'] === 'pago' ? ($c['valor_recebido'] ?? $c['valor']) : null,
        'status' => fn ($c) => contaStatusLabel(statusTelaParcela($c)),
    ];
}

function colunasListaPagar(): array
{
    return [
        'descricao' => 'descricao',
        'fornecedor' => fn ($c) => $c['fornecedor_nome'] ?: $c['categoria_nome'],
        'vencimento' => 'data_vencimento',
        'valor' => 'valor',
        'pago_em' => fn ($c) => $c['status'] === 'pago' ? $c['data_pagamento'] : null,
        'status' => fn ($c) => contaStatusLabel($c['status'] === 'pendente' && vencimentoEmAtraso($c['data_vencimento']) ? 'vencido' : $c['status']),
    ];
}

function opcoesAgruparReceber(): array
{
    return ['' => 'Sem agrupar (por data)', 'turma' => 'Por turma', 'curso' => 'Por curso', 'aluno' => 'Por aluno', 'tipo' => 'Por tipo'];
}

// Parcela paga conta pelo que entrou de fato (pode ter tido desconto de
// pontualidade); as demais, pelo valor da parcela.
function valorExibidoReceber(array $c): float
{
    return $c['status'] === 'pago' && $c['valor_recebido'] !== null ? (float) $c['valor_recebido'] : (float) $c['valor'];
}

/**
 * Agrupa os lançamentos (turma, curso, aluno ou tipo). O que não tem
 * turma/aluno vai para um grupo "sem ..." no fim; dentro do grupo segue a
 * ordem da data. Cada grupo tem uma chave curta e estável ('id') para a
 * tela lembrar quais estão abertos e a impressão repetir isso.
 * Sem agrupamento, devolve um grupo só com tudo.
 */
function agruparContasReceber(array $contas, string $agrupar): array
{
    $grupos = [];
    foreach ($contas as $c) {
        [$chave, $nome] = match ($agrupar) {
            'turma' => $c['turma_nome'] ? ['t' . $c['curso_nome'] . ' · ' . $c['turma_nome'], $c['curso_nome'] . ' · ' . $c['turma_nome']] : ['~', 'Sem turma (lançamentos avulsos)'],
            'curso' => $c['curso_nome'] ? ['c' . $c['curso_nome'], $c['curso_nome']] : ['~', 'Sem curso (lançamentos avulsos)'],
            'aluno' => $c['aluno_id'] ? ['a' . $c['aluno_nome'] . $c['aluno_id'], $c['aluno_nome']] : ['~', 'Sem aluno'],
            'tipo' => match (true) {
                $c['matricula_id'] && $c['categoria_chave'] === 'taxa_matricula' => ['1', 'Taxa de matrícula'],
                $c['matricula_id'] && $c['categoria_chave'] === 'mensalidade' => ['2', 'Mensalidade'],
                default => ['3', 'Avulso'],
            },
            default => ['', ''],
        };
        $grupos[$chave] ??= ['id' => substr(md5($agrupar . '|' . $chave), 0, 10), 'nome' => $nome, 'contas' => [], 'total' => 0.0,
            'aluno_id' => $agrupar === 'aluno' ? $c['aluno_id'] : null];
        $grupos[$chave]['contas'][] = $c;
        $grupos[$chave]['total'] += valorExibidoReceber($c);
    }
    ksort($grupos, SORT_NATURAL | SORT_FLAG_CASE);
    return array_values($grupos);
}

/* ---------------- Matrícula de aluno inadimplente ---------------- */

// Quanto o aluno tem vencido e não pago (todas as turmas e avulsos).
function valorAtrasoAluno(PDO $pdo, int $alunoId): float
{
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(valor), 0) FROM contas_receber WHERE aluno_id = ? AND status = 'pendente' AND data_vencimento < " . sqlCorteAtraso());
    $stmt->execute([$alunoId]);
    return (float) $stmt->fetchColumn();
}

// 'permitir', 'bloquear' ou 'autorizar' (Configurações › Matrículas).
function regraMatriculaInadimplente(PDO $pdo): string
{
    $regra = buscarConfiguracoes($pdo)['matricula_inadimplente'] ?? 'permitir';
    return in_array($regra, ['bloquear', 'autorizar'], true) ? $regra : 'permitir';
}

// Liberação aprovada por um administrador e ainda não usada (vale 2 dias).
function liberacaoAprovadaAluno(PDO $pdo, int $alunoId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT l.*, u.nome AS decidido_por_nome FROM liberacoes_inadimplencia l LEFT JOIN usuarios u ON u.id = l.decidido_por
         WHERE l.aluno_id = ? AND l.status = 'aprovada' AND l.decidido_em >= NOW() - INTERVAL 2 DAY
         ORDER BY l.decidido_em DESC LIMIT 1"
    );
    $stmt->execute([$alunoId]);
    return $stmt->fetch() ?: null;
}

/**
 * Confere usuário (e-mail) e senha de um administrador ativo, para liberar
 * na hora uma matrícula de inadimplente. Com limite de tentativas.
 * Retorna o administrador ou uma mensagem de erro.
 */
function validarAdministradorPresente(PDO $pdo, string $email, string $senha): array
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || $senha === '') {
        return ['ok' => false, 'mensagem' => 'Informe o e-mail e a senha do administrador.'];
    }
    if (limiteDeTentativasExcedido($pdo, 'liberacao_admin', $email, 5, 20, 15)) {
        return ['ok' => false, 'mensagem' => 'Muitas tentativas. Aguarde alguns minutos.'];
    }
    $stmt = $pdo->prepare(
        'SELECT u.id, u.nome, u.senha FROM usuarios u JOIN perfis p ON p.id = u.perfil_id
         WHERE LOWER(u.email) = ? AND u.ativo = 1 AND p.administrador = 1'
    );
    $stmt->execute([$email]);
    $admin = $stmt->fetch();
    if (!$admin || !password_verify($senha, $admin['senha'])) {
        registrarTentativaAcesso($pdo, 'liberacao_admin', $email);
        return ['ok' => false, 'mensagem' => 'Usuário ou senha de administrador inválidos.'];
    }
    limparTentativasAcesso($pdo, 'liberacao_admin', $email);
    return ['ok' => true, 'id' => (int) $admin['id'], 'nome' => $admin['nome']];
}


// ---------------------------------------------------------------------
// Histórico da parcela
// ---------------------------------------------------------------------

/**
 * Grava um acontecimento no histórico da parcela (edição, baixa manual,
 * estorno, cancelamento...). Quem fez sai da sessão: usuário do sistema,
 * aluno no portal ou "Sistema". Nunca derruba a operação principal.
 */
function registrarHistoricoParcela(PDO $pdo, int $contaReceberId, string $tipo, string $descricao, ?string $quando = null): void
{
    // $quando: data do acontecimento quando não é agora (ex.: a data da baixa informada pelo banco).
    try {
        $usuarioId = function_exists('usuarioLogado') && usuarioLogado() ? usuarioAtualId() : null;
        $nome = $usuarioId ? usuarioAtualNome() : (function_exists('alunoLogado') && alunoLogado() ? 'Aluno pelo portal' : 'Sistema');
        $pdo->prepare('INSERT INTO parcela_historico (conta_receber_id, usuario_id, usuario_nome, tipo, descricao, criado_em) VALUES (?, ?, ?, ?, ?, COALESCE(?, NOW()))')
            ->execute([$contaReceberId, $usuarioId, $nome, $tipo, mb_strimwidth($descricao, 0, 255, '…', 'UTF-8'), $quando]);
    } catch (Throwable $e) {
        error_log('[Histórico parcela] ' . $e->getMessage());
    }
}

/**
 * Linha do tempo da parcela, do lançamento ao pagamento: junta o histórico
 * gravado, o que foi trocado com o banco (auditoria) e os avisos de
 * pagamento recebidos. Cada item: ['quando', 'quem', 'titulo', 'detalhe',
 * 'icone', 'cor'], em ordem cronológica.
 */
function historicoParcela(PDO $pdo, int $contaReceberId): array
{
    $stmt = $pdo->prepare(
        'SELECT cr.*, u.nome AS lancado_por, m.id AS matricula FROM contas_receber cr
         LEFT JOIN usuarios u ON u.id = cr.usuario_id LEFT JOIN matriculas m ON m.id = cr.matricula_id WHERE cr.id = ?'
    );
    $stmt->execute([$contaReceberId]);
    $parcela = $stmt->fetch();
    if (!$parcela) {
        return [];
    }
    $itens = [];
    // $ordem desempata o que aconteceu no mesmo segundo: lançamento, depois
    // o banco (a instrução vai antes de salvar), depois o histórico, depois avisos.
    $item = fn ($quando, $quem, $titulo, $detalhe, $icone, $cor, $ordem = 2) => compact('quando', 'quem', 'titulo', 'detalhe', 'icone', 'cor', 'ordem');

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM parcela_historico WHERE conta_receber_id = ? AND tipo = 'edicao'");
    $stmt->execute([$contaReceberId]);
    $foiAlterada = (int) $stmt->fetchColumn() > 0;
    $itens[] = $item($parcela['criado_em'], $parcela['lancado_por'] ?: ($parcela['matricula'] ? 'Sistema' : '-'),
        'Lançamento', trim(($parcela['matricula'] ? 'Gerada pela matrícula' : '')
            . ($foiAlterada ? '' : ($parcela['matricula'] ? ' · ' : '') . formatMoney($parcela['valor']) . ' com vencimento em ' . formatDate($parcela['data_vencimento']))),
        'bi-plus-circle', 'secondary', 0);

    $estilos = [
        'edicao' => ['Alteração', 'bi-pencil', 'warning'],
        'baixa' => ['Baixa manual', 'bi-check-circle', 'success'],
        'estorno' => ['Estorno da baixa', 'bi-arrow-counterclockwise', 'danger'],
        'cancelamento' => ['Cancelamento', 'bi-x-circle', 'danger'],
        'boleto_baixado' => ['Boleto baixado no banco', 'bi-slash-circle', 'secondary'],
        'boleto_ligado' => ['Boleto do banco ligado à parcela', 'bi-link-45deg', 'info'],
    ];
    $stmt = $pdo->prepare('SELECT * FROM parcela_historico WHERE conta_receber_id = ? ORDER BY id');
    $stmt->execute([$contaReceberId]);
    $temBaixaManual = false;
    foreach ($stmt->fetchAll() as $h) {
        [$titulo, $icone, $cor] = $estilos[$h['tipo']] ?? [ucfirst($h['tipo']), 'bi-dot', 'secondary'];
        $temBaixaManual = $temBaixaManual || $h['tipo'] === 'baixa';
        $itens[] = $item($h['criado_em'], $h['usuario_nome'] ?: 'Sistema', $titulo, $h['descricao'], $icone, $cor);
    }

    // O que foi enviado ao banco (sem pedidos de token e consultas).
    $rotulos = [
        'registro_boleto' => ['Boleto + Pix gerado no Itaú', 'Itaú recusou gerar o boleto', 'bi-bank'],
        'baixa_boleto' => ['Boleto baixado (cancelado) no Itaú', 'Itaú recusou a baixa do boleto', 'bi-bank'],
        'alteracao_valor' => ['Valor do boleto alterado no Itaú', 'Itaú recusou mudar o valor', 'bi-bank'],
        'alteracao_vencimento' => ['Vencimento do boleto alterado no Itaú', 'Itaú recusou mudar o vencimento', 'bi-bank'],
        'alteracao_desconto' => ['Desconto do boleto alterado no Itaú', 'Itaú recusou mudar o desconto', 'bi-bank'],
    ];
    $stmt = $pdo->prepare(
        "SELECT bc.*, u.nome AS usuario_nome, a.nome AS aluno_nome FROM banco_chamadas bc
         LEFT JOIN usuarios u ON u.id = bc.usuario_id LEFT JOIN alunos a ON a.id = bc.aluno_id
         WHERE bc.conta_receber_id = ? AND bc.operacao IN ('" . implode("','", array_keys($rotulos)) . "') ORDER BY bc.id"
    );
    $stmt->execute([$contaReceberId]);
    foreach ($stmt->fetchAll() as $c) {
        [$ok, $falha, $icone] = $rotulos[$c['operacao']];
        $quem = $c['origem'] === 'portal' ? ($c['aluno_nome'] ?: 'Aluno') . ' (portal)' : ($c['origem'] === 'automatico' ? 'Sistema' : ($c['usuario_nome'] ?: '-'));
        $numero = nossoNumeroDaChamadaBanco($c);
        $corpo = json_decode((string) $c['requisicao'], true) ?: [];
        $detalhe = $numero ? 'Nosso nº ' . formatarNossoNumeroItau($numero) : '';
        if ($c['operacao'] === 'alteracao_valor' && isset($corpo['valor_titulo'])) {
            $detalhe .= ' · novo valor ' . formatMoney((float) $corpo['valor_titulo']);
        } elseif ($c['operacao'] === 'alteracao_vencimento' && isset($corpo['data_vencimento'])) {
            $detalhe .= ' · novo vencimento ' . formatDate($corpo['data_vencimento']);
        } elseif ($c['operacao'] === 'registro_boleto' && $c['sucesso']) {
            $individual = ($corpo['data'] ?? $corpo)['dado_boleto']['dados_individuais_boleto'][0] ?? [];
            $valorBoleto = $individual['valor_titulo'] ?? null;
            if ($valorBoleto !== null) {
                // Cobrança v2 manda o valor em 17 dígitos com 2 casas.
                $valorBoleto = ctype_digit((string) $valorBoleto) ? (int) $valorBoleto / 100 : (float) $valorBoleto;
                $detalhe .= ' · ' . formatMoney($valorBoleto) . (isset($individual['data_vencimento']) ? ' para ' . formatDate($individual['data_vencimento']) : '');
            }
        }
        if (!$c['sucesso']) {
            $detalhe .= ($detalhe ? ' · ' : '') . ($c['mensagem'] ?: 'HTTP ' . $c['status_http']);
        } elseif (str_contains((string) $c['resposta'], 'Aguardando aprova')) {
            $detalhe .= ' · aguardando aprovação no Itaú';
        }
        $itens[] = $item($c['criado_em'], $quem, $c['sucesso'] ? $ok : $falha, $detalhe, $icone, $c['sucesso'] ? 'primary' : 'danger', 1);
    }

    // Avisos de pagamento que o banco mandou.
    $stmt = $pdo->prepare('SELECT * FROM webhook_eventos WHERE conta_receber_id = ? ORDER BY id');
    $stmt->execute([$contaReceberId]);
    $temAvisoPago = false;
    foreach ($stmt->fetchAll() as $ev) {
        $temAvisoPago = $temAvisoPago || $ev['status'] === 'processado';
        $tipo = $ev['tipo_notificacao'] === 'PIX' ? 'Pix' : 'boleto' . ($ev['tipo_notificacao'] ? ' (' . strtolower(str_replace('_', ' ', $ev['tipo_notificacao'])) . ')' : '');
        $pago = $ev['status'] === 'processado';
        $itens[] = $item($ev['criado_em'], 'Itaú',
            $pago ? 'Pago — aviso de ' . $tipo : 'Aviso de ' . $tipo . ' recebido',
            trim(($ev['valor_pago'] !== null ? formatMoney($ev['valor_pago']) : '') . ($ev['data_pagamento'] ? ' em ' . formatDate($ev['data_pagamento']) : '') . ' · ' . $ev['mensagem'], ' ·'),
            $pago ? 'bi-cash-coin' : 'bi-broadcast', $pago ? 'success' : 'secondary', 3);
    }

    // Baixa pelo banco sem aviso: achada na conferência de boletos (consulta ao Itaú).
    if ($parcela['status'] === 'pago' && $parcela['baixa_origem'] === 'banco' && !$temAvisoPago) {
        $itens[] = $item($parcela['data_recebimento'] . ' 12:00:00', 'Itaú', 'Pago — achado na conferência de boletos',
            formatMoney($parcela['valor_recebido'] ?? $parcela['valor']) . ' em ' . formatDate($parcela['data_recebimento']) . ' · o banco não mandou aviso', 'bi-cash-coin', 'success', 3);
    }

    // Baixa manual de antes do histórico existir.
    if ($parcela['status'] === 'pago' && $parcela['baixa_origem'] === 'manual' && !$temBaixaManual) {
        $itens[] = $item($parcela['data_recebimento'] . ' 12:00:00', '-', 'Baixa manual',
            formatMoney($parcela['valor_recebido'] ?? $parcela['valor']) . ' recebido em ' . formatDate($parcela['data_recebimento']), 'bi-check-circle', 'success');
    }

    usort($itens, fn ($a, $b) => [(string) $a['quando'], $a['ordem']] <=> [(string) $b['quando'], $b['ordem']]);
    return $itens;
}

/**
 * Exclui uma parcela a receber. Se ela já passou pelo banco (tem cobrança),
 * não some: o boleto registrado recebe a baixa no banco antes (sem a baixa,
 * nada muda) e a parcela fica como cancelada, guardando o histórico.
 * Parcela paga pelo banco não sai. Retorna ['ok' => bool, 'mensagem' =>
 * string, 'resultado' => 'excluida'|'cancelada'|null, 'aguardando' => bool].
 */
function excluirParcelaReceber(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM contas_receber WHERE id = ?');
    $stmt->execute([$id]);
    $conta = $stmt->fetch();
    if (!$conta) {
        return ['ok' => false, 'mensagem' => 'Lançamento não encontrado.', 'resultado' => null, 'aguardando' => false];
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM cobrancas_bancarias WHERE conta_receber_id = ?');
    $stmt->execute([$id]);
    if ((int) $stmt->fetchColumn() === 0) {
        $pdo->prepare('DELETE FROM contas_receber WHERE id = ?')->execute([$id]);
        if ($conta['aluno_id']) {
            sincronizarDocumentosAluno($pdo, (int) $conta['aluno_id']); // pode ter saído da inadimplência
        }
        registrarAtividade('contas_receber', 'exclusao', 'Conta a receber excluída: ' . $conta['descricao'] . ' - ' . formatMoney($conta['valor']));
        return ['ok' => true, 'mensagem' => 'Lançamento excluído.', 'resultado' => 'excluida', 'aguardando' => false];
    }

    if ($conta['status'] === 'pago' && ($conta['baixa_origem'] ?? '') === 'banco') {
        return ['ok' => false, 'mensagem' => $conta['descricao'] . ': já foi paga pelo banco e não pode ser excluída.', 'resultado' => null, 'aguardando' => false];
    }
    if ($conta['excluido_em']) {
        return ['ok' => true, 'mensagem' => $conta['descricao'] . ' já estava excluída.', 'resultado' => 'cancelada', 'aguardando' => false];
    }
    $baixa = ['ok' => true, 'havia_boleto' => false, 'mensagem' => ''];
    if ($conta['status'] === 'pendente') {
        $baixa = baixarBoletoBancoItau($pdo, $id);
        if (!$baixa['ok']) {
            return ['ok' => false, 'mensagem' => $conta['descricao'] . ': ' . $baixa['mensagem'] . ' A parcela não foi excluída.', 'resultado' => null, 'aguardando' => false];
        }
    }
    // Já passou pelo banco: não apaga (o histórico do boleto fica); some das
    // telas e vai para o filtro "Excluídas".
    $pdo->prepare("UPDATE contas_receber SET status = 'cancelado', excluido_em = NOW() WHERE id = ?")->execute([$id]);
    sincronizarDocumentosPelaParcela($pdo, $id); // pode ter saído da inadimplência
    registrarHistoricoParcela($pdo, $id, 'cancelamento', 'Excluída pelo usuário' . ($baixa['havia_boleto'] ? ' — boleto baixado no banco' : '') . ' (fica no filtro "Excluídas", porque já passou pelo banco)');
    registrarAtividade('contas_receber', 'exclusao', 'Conta a receber excluída (já tinha passado pelo banco): ' . $conta['descricao'] . ' - ' . formatMoney($conta['valor']));
    $aguardando = str_contains($baixa['mensagem'], AVISO_APROVACAO_ITAU);
    return [
        'ok' => true,
        'resultado' => 'cancelada',
        'aguardando' => $aguardando,
        'mensagem' => ($baixa['havia_boleto'] ? ($aguardando ? $baixa['mensagem'] . ' ' : 'Boleto baixado no banco. ') : '')
            . 'Parcela excluída — como já passou pelo banco, ela fica guardada no filtro "Excluídas".',
    ];
}

/**
 * Muda a forma de pagamento de uma parcela em aberto. Indo para uma forma
 * que não é boleto/Pix (cartão, dinheiro...), o boleto que já estiver no
 * banco é baixado antes — o aluno não pode pagar duas vezes. Se o banco
 * recusar a baixa, nada muda.
 * Retorna ['ok' => bool, 'mensagem' => string, 'mudou' => bool].
 */
function trocarFormaParcela(PDO $pdo, int $id, ?int $formaNova): array
{
    $stmt = $pdo->prepare('SELECT cr.*, fp.nome AS forma_nome FROM contas_receber cr LEFT JOIN formas_pagamento fp ON fp.id = cr.forma_pagamento_id WHERE cr.id = ?');
    $stmt->execute([$id]);
    $parcela = $stmt->fetch();
    if (!$parcela || $parcela['status'] !== 'pendente' || $parcela['excluido_em']) {
        return ['ok' => false, 'mensagem' => 'Só parcelas em aberto mudam de forma de pagamento.', 'mudou' => false];
    }
    if ((int) $parcela['forma_pagamento_id'] === (int) $formaNova) {
        return ['ok' => true, 'mensagem' => '', 'mudou' => false];
    }
    $stmt = $pdo->prepare('SELECT nome FROM formas_pagamento WHERE id = ?');
    $stmt->execute([$formaNova]);
    $nomeNova = $formaNova ? (string) $stmt->fetchColumn() : '';
    if ($formaNova && $nomeNova === '') {
        return ['ok' => false, 'mensagem' => 'Forma de pagamento não encontrada.', 'mudou' => false];
    }

    $aviso = '';
    if (!formaCobraOnline($pdo, $formaNova)) {
        $baixa = baixarBoletoBancoItau($pdo, $id);
        if (!$baixa['ok']) {
            return ['ok' => false, 'mensagem' => $parcela['descricao'] . ': ' . $baixa['mensagem'] . ' A forma de pagamento não foi mudada.', 'mudou' => false];
        }
        $aviso = $baixa['havia_boleto'] ? ' — boleto/Pix baixado no banco' : '';
    }
    $pdo->prepare('UPDATE contas_receber SET forma_pagamento_id = ? WHERE id = ?')->execute([$formaNova, $id]);
    registrarHistoricoParcela($pdo, $id, 'edicao', 'Forma de pagamento: ' . ($parcela['forma_nome'] ?: 'nenhuma') . ' → ' . ($nomeNova ?: 'nenhuma') . $aviso);
    return ['ok' => true, 'mensagem' => $parcela['descricao'] . ': ' . ($nomeNova ?: 'sem forma') . $aviso, 'mudou' => true,
        'resumo' => ($parcela['forma_nome'] ?: 'nenhuma') . ' → ' . ($nomeNova ?: 'nenhuma') . $aviso];
}

/**
 * Nome da forma de pagamento com o tipo de cobrança, para as listas de
 * escolha: "Boleto Bancário (boleto + Pix)", "Cartão de crédito (na
 * secretaria)". Não repete o que o nome já diz ("Pix", não "Pix (Pix)").
 */
function rotuloFormaPagamento(array $forma): string
{
    $nome = (string) $forma['nome'];
    $instrumento = $forma['instrumento'] ?? null;
    if ($instrumento === null) {
        return $nome;
    }
    $minusculo = mb_strtolower($nome, 'UTF-8');
    $temBoleto = str_contains($minusculo, 'boleto');
    $temPix = str_contains($minusculo, 'pix');
    $tipo = match ($instrumento) {
        'boleto_pix' => $temBoleto && $temPix ? '' : 'boleto + Pix',
        'boleto' => $temBoleto ? '' : 'boleto',
        'pix' => $temPix ? '' : 'Pix',
        default => 'na secretaria',
    };
    return $tipo === '' ? $nome : $nome . ' (' . $tipo . ')';
}

/**
 * Selo da parcela no banco (Itaú), para as listas de parcelas: "Boleto
 * enviado · nº ..." (registrado, pago ou enviando) ou "Boleto com erro" (a
 * última tentativa falhou). Sem boleto valendo (nunca enviado ou baixado):
 * vazio.
 */
function seloBancoParcela(PDO $pdo, int $parcelaId): string
{
    static $consulta = null;
    $consulta ??= $pdo->prepare('SELECT status, nosso_numero, mensagem_erro FROM cobrancas_bancarias WHERE conta_receber_id = ? ORDER BY id DESC LIMIT 1');
    $consulta->execute([$parcelaId]);
    $c = $consulta->fetch();
    if (!$c || $c['status'] === 'baixada') {
        return '';
    }
    if ($c['status'] === 'erro') {
        return '<span class="badge text-bg-danger fw-normal" title="' . e((string) ($c['mensagem_erro'] ?: 'Veja a Auditoria do banco.')) . '"><i class="bi bi-exclamation-triangle"></i> Boleto com erro</span>';
    }
    return '<span class="badge text-bg-success fw-normal" title="Enviado ao Itaú"><i class="bi bi-bank"></i> Boleto enviado · nº ' . e(formatarNossoNumeroItau((int) $c['nosso_numero'])) . '</span>';
}

// Filtro de contas a receber pela situação do boleto no banco.
function opcoesFiltroBoletoReceber(): array
{
    return ['' => 'Boleto: todos', 'enviado' => 'Boleto enviado', 'nao_enviado' => 'Boleto não enviado', 'erro' => 'Boleto com erro'];
}
