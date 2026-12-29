<?php

// Colunas de cada lista (tela e impressão). O usuário escolhe quais aparecem
// e em que ordem (botão de colunas acima da tabela); a impressão sai igual.
// Formato de cada coluna: ver includes/listagem.php.

function telasComColunas(): array
{
    return ['alunos' => 'Alunos', 'matriculas' => 'Matrículas', 'turmas' => 'Turmas', 'cursos' => 'Cursos', 'contas_receber' => 'Contas a receber', 'contas_pagar' => 'Contas a pagar'];
}

function definicaoColunasTela(PDO $pdo, string $tela): array
{
    return match ($tela) {
        'alunos' => colunasTelaAlunos(),
        'matriculas' => colunasTelaMatriculas(),
        'turmas' => colunasTelaTurmas(),
        'cursos' => colunasTelaCursos(),
        'contas_receber' => colunasTelaReceber($pdo),
        'contas_pagar' => colunasTelaPagar(),
        default => [],
    };
}

function seloAtivo(bool $ativo): string
{
    return $ativo ? '<span class="badge text-bg-success">Ativo</span>' : '<span class="badge text-bg-secondary">Inativo</span>';
}

function colunasTelaAlunos(): array
{
    $colunas = [
        'ra' => ['rotulo' => 'RA', 'ordem' => 'ra', 'classe' => 'text-nowrap small text-muted',
            'html' => fn ($a) => e($a['ra'] ?: '-'), 'texto' => fn ($a) => $a['ra'] ?: '-'],
        'nome' => ['rotulo' => 'Nome', 'ordem' => 'nome',
            'html' => fn ($a) => e($a['nome']), 'texto' => fn ($a) => $a['nome']],
        'cpf' => ['rotulo' => 'CPF', 'ordem' => 'cpf', 'classe' => 'text-nowrap',
            // Na lista (e na impressão dela) fica sempre mascarado, sem o olhinho — ele fica na ficha do aluno.
            'html' => fn ($a) => e(cpfMascarado($a['cpf']) ?: '-'), 'texto' => fn ($a) => cpfMascarado($a['cpf']) ?: '-'],
        'telefone' => ['rotulo' => 'Telefone', 'ordem' => 'telefone', 'classe' => 'text-nowrap',
            'html' => fn ($a) => e(telefoneFormatado($a['telefone']) ?: '-'), 'texto' => fn ($a) => telefoneFormatado($a['telefone']) ?: '-'],
        'email' => ['rotulo' => 'E-mail', 'ordem' => 'email', 'padrao' => false,
            'html' => fn ($a) => e($a['email'] ?: '-'), 'texto' => fn ($a) => $a['email'] ?: '-'],
        'nascimento' => ['rotulo' => 'Nascimento', 'ordem' => 'nascimento', 'classe' => 'text-nowrap', 'padrao' => false,
            'html' => fn ($a) => $a['data_nascimento'] ? formatDate($a['data_nascimento']) : '-', 'texto' => fn ($a) => $a['data_nascimento'] ? formatDate($a['data_nascimento']) : '-'],
        'matriculas' => ['rotulo' => 'Matrículas ativas', 'ordem' => 'matriculas', 'classe' => 'text-center',
            'html' => fn ($a) => (string) (int) $a['matriculas_ativas'], 'texto' => fn ($a) => (string) (int) $a['matriculas_ativas']],
        'financeiro' => ['rotulo' => 'Financeiro', 'ordem' => 'financeiro',
            'html' => fn ($a) => (float) $a['valor_vencido'] > 0
                ? '<span class="badge text-bg-danger">Em atraso · ' . formatMoney($a['valor_vencido']) . '</span>'
                : '<span class="badge text-bg-success">Em dia</span>',
            'texto' => fn ($a) => (float) $a['valor_vencido'] > 0 ? 'Em atraso · ' . formatMoney($a['valor_vencido']) : 'Em dia'],
        'situacao' => ['rotulo' => 'Situação', 'ordem' => 'situacao',
            'html' => fn ($a) => seloAtivo((bool) $a['ativo']), 'texto' => fn ($a) => $a['ativo'] ? 'Ativo' : 'Inativo'],
    ];
    if (!usuarioPodeVerInadimplencia()) {
        unset($colunas['financeiro']);
    }
    return $colunas;
}

function colunasTelaMatriculas(): array
{
    $mensalidade = fn ($m) => valorMensalidadeComDesconto((float) $m['valor_mensalidade'], (float) $m['desconto_percentual']);
    $parcelas = fn ($m) => $m['pagamento_avista'] ? 'À vista' : (int) $m['num_parcelas'] . '×';
    $colunas = [
        'aluno' => ['rotulo' => 'Aluno', 'ordem' => 'aluno',
            'html' => fn ($m) => e($m['aluno_nome']), 'texto' => fn ($m) => $m['aluno_nome']],
        'ra' => ['rotulo' => 'RA', 'ordem' => 'ra', 'classe' => 'text-nowrap small text-muted',
            'html' => fn ($m) => e($m['ra'] ?: '-'), 'texto' => fn ($m) => $m['ra'] ?: '-'],
        'cpf' => ['rotulo' => 'CPF', 'ordem' => 'cpf', 'classe' => 'text-nowrap', 'padrao' => false,
            'html' => fn ($m) => e(cpfMascarado($m['cpf']) ?: '-'), 'texto' => fn ($m) => cpfMascarado($m['cpf']) ?: '-'],
        'telefone' => ['rotulo' => 'Telefone', 'ordem' => 'telefone', 'classe' => 'text-nowrap', 'padrao' => false,
            'html' => fn ($m) => e(telefoneFormatado($m['telefone']) ?: '-'), 'texto' => fn ($m) => telefoneFormatado($m['telefone']) ?: '-'],
        'curso' => ['rotulo' => 'Curso', 'ordem' => 'curso',
            'html' => fn ($m) => e($m['curso_nome']), 'texto' => fn ($m) => $m['curso_nome']],
        'turma' => ['rotulo' => 'Turma', 'ordem' => 'turma',
            'html' => fn ($m) => e($m['turma_nome']), 'texto' => fn ($m) => $m['turma_nome']],
        'data' => ['rotulo' => 'Matrícula em', 'ordem' => 'data', 'classe' => 'text-nowrap',
            'html' => fn ($m) => formatDate($m['data_matricula']), 'texto' => fn ($m) => formatDate($m['data_matricula'])],
        'status' => ['rotulo' => 'Situação', 'ordem' => 'status',
            'html' => fn ($m) => '<span class="badge ' . matriculaStatusBadgeClass($m['status']) . '">' . e(matriculaStatusLabel($m['status'])) . '</span>',
            'texto' => fn ($m) => matriculaStatusLabel($m['status'])],
        'origem' => ['rotulo' => 'Origem', 'ordem' => 'origem', 'padrao' => false,
            'html' => fn ($m) => $m['origem'] === 'portal' ? 'Portal' : 'Secretaria', 'texto' => fn ($m) => $m['origem'] === 'portal' ? 'Portal' : 'Secretaria'],
        'mensalidade' => ['rotulo' => 'Mensalidade', 'ordem' => 'mensalidade', 'classe' => 'text-end text-nowrap', 'padrao' => false,
            'html' => fn ($m) => formatMoney($mensalidade($m)), 'texto' => fn ($m) => formatMoney($mensalidade($m))],
        'parcelas' => ['rotulo' => 'Parcelas', 'ordem' => 'parcelas', 'classe' => 'text-center', 'padrao' => false,
            'html' => fn ($m) => e($parcelas($m)), 'texto' => $parcelas],
        'financeiro' => ['rotulo' => 'Financeiro', 'ordem' => 'financeiro',
            'html' => fn ($m) => (float) $m['valor_vencido'] > 0
                ? '<span class="badge text-bg-danger">Em atraso · ' . formatMoney($m['valor_vencido']) . '</span>'
                : '<span class="badge text-bg-success">Em dia</span>',
            'texto' => fn ($m) => (float) $m['valor_vencido'] > 0 ? 'Em atraso · ' . formatMoney($m['valor_vencido']) : 'Em dia'],
        'postits' => ['rotulo' => 'Post-its', 'ordem' => 'postits', 'classe' => 'text-center',
            'html' => fn ($m) => (int) $m['postits'] ? '<span class="badge text-bg-warning" title="Post-its em aberto no aluno"><i class="bi bi-sticky"></i> ' . (int) $m['postits'] . '</span>' : '',
            'texto' => fn ($m) => (int) $m['postits'] ? (string) (int) $m['postits'] : ''],
        'matriculado_por' => ['rotulo' => 'Matriculado por', 'ordem' => 'matriculado_por', 'padrao' => false,
            'html' => fn ($m) => e($m['origem'] === 'portal' ? 'Portal' : ($m['usuario_nome'] ?: '-')), 'texto' => fn ($m) => $m['origem'] === 'portal' ? 'Portal' : ($m['usuario_nome'] ?: '-')],
    ];
    if (!usuarioPodeVerInadimplencia()) {
        unset($colunas['financeiro']);
    }
    return $colunas;
}

function colunasTelaTurmas(): array
{
    $vagasLivres = fn ($t) => max(0, (int) $t['vagas'] - (int) $t['alunos_ativos'] - (int) $t['reservas']);
    // Turma só à vista (sem valor a prazo): mostra o preço à vista.
    $soAvista = fn ($t) => (float) $t['valor_total'] <= 0 && $t['valor_avista'] !== null && (float) $t['valor_avista'] > 0;
    $mensalidadeTurma = fn ($t) => (float) $t['valor_mensalidade'] > 0 ? formatMoney($t['valor_mensalidade'])
        : ($soAvista($t) ? formatMoney($t['valor_avista']) . ' à vista' : '-');
    $totalTurma = fn ($t) => (float) $t['valor_total'] > 0 ? formatMoney($t['valor_total']) : ($soAvista($t) ? formatMoney($t['valor_avista']) : '-');
    return [
        // Capa da turma (Álbum ou Editar) em miniatura ao lado do nome.
        'turma' => ['rotulo' => 'Turma', 'ordem' => 'turma',
            'html' => fn ($t) => '<div class="d-flex align-items-center gap-2">'
                . ($t['portal_imagem']
                    ? '<img src="' . e($t['portal_imagem']) . '" alt="" loading="lazy" class="rounded flex-shrink-0" style="width: 64px; aspect-ratio: 16/9; object-fit: cover;">'
                    : '<span class="rounded flex-shrink-0 d-inline-flex align-items-center justify-content-center text-muted" style="width: 64px; aspect-ratio: 16/9; background: var(--bs-tertiary-bg);"><i class="bi bi-image"></i></span>')
                . '<div>' . e($t['nome']) . ($t['horario'] ? '<div class="small text-muted">' . e($t['horario']) . '</div>' : '') . '</div></div>',
            'texto' => fn ($t) => $t['nome'] . ($t['horario'] ? ' (' . $t['horario'] . ')' : '')],
        'curso' => ['rotulo' => 'Curso', 'ordem' => 'curso',
            'html' => fn ($t) => e($t['curso_nome']), 'texto' => fn ($t) => $t['curso_nome']],
        'professor' => ['rotulo' => 'Professor', 'ordem' => 'professor', 'padrao' => false,
            'html' => fn ($t) => e($t['professor_nome'] ?: '-'), 'texto' => fn ($t) => $t['professor_nome'] ?: '-'],
        'periodo' => ['rotulo' => 'Período', 'ordem' => 'periodo',
            'html' => fn ($t) => e(periodoTurma($t)), 'texto' => fn ($t) => periodoTurma($t)],
        'mensalidade' => ['rotulo' => 'Mensalidade', 'ordem' => 'mensalidade', 'classe' => 'text-end text-nowrap',
            'html' => fn ($t) => e($mensalidadeTurma($t)), 'texto' => $mensalidadeTurma],
        'valor_total' => ['rotulo' => 'Valor total', 'ordem' => 'valor_total', 'classe' => 'text-end text-nowrap',
            'html' => fn ($t) => e($totalTurma($t)), 'texto' => $totalTurma],
        'alunos' => ['rotulo' => 'Alunos', 'ordem' => 'alunos', 'classe' => 'text-center',
            'html' => fn ($t) => (int) $t['alunos_ativos'] . '/' . (int) $t['vagas']
                . ($t['reservas'] ? '<div class="small text-muted" title="Vagas reservadas pela secretaria"><i class="bi bi-bookmark"></i> +' . (int) $t['reservas'] . ' reserv.</div>' : '')
                . ((int) $t['alunos_ativos'] + (int) $t['reservas'] >= (int) $t['vagas'] ? ' <span class="badge text-bg-warning">Lotada</span>' : ''),
            'texto' => fn ($t) => (int) $t['alunos_ativos'] . '/' . (int) $t['vagas'] . ($t['reservas'] ? ' (+' . (int) $t['reservas'] . ' reserv.)' : '')],
        'vagas_livres' => ['rotulo' => 'Vagas livres', 'ordem' => 'vagas_livres', 'classe' => 'text-center', 'padrao' => false,
            'html' => fn ($t) => (string) $vagasLivres($t), 'texto' => fn ($t) => (string) $vagasLivres($t)],
        'situacao' => ['rotulo' => 'Situação', 'ordem' => 'situacao',
            // Turma com início a definir: alunos só com a taxa lançada.
            'html' => fn ($t) => badgeSituacaoTurma($t['situacao_nome'], $t['situacao_cor'])
                . (!empty($t['mensalidades_pendentes']) ? '<div class="small text-warning-emphasis mt-1 text-nowrap" title="Só a taxa de matrícula foi lançada. Abra a turma e use o botão Financeiro."><i class="bi bi-hourglass-split"></i> ' . ' financeiro pendente</div>' : ''),
            'texto' => fn ($t) => $t['situacao_nome'] . (!empty($t['mensalidades_pendentes']) ? ' (' .  ' financeiro pendentes)' : '')],
    ];
}

function colunasTelaCursos(): array
{
    return [
        'curso' => ['rotulo' => 'Curso', 'ordem' => 'curso',
            'html' => fn ($c) => e($c['nome']), 'texto' => fn ($c) => $c['nome']],
        'carga' => ['rotulo' => 'Carga horária', 'ordem' => 'carga', 'classe' => 'text-end',
            'html' => fn ($c) => $c['carga_horaria'] ? (int) $c['carga_horaria'] . ' h' : '-', 'texto' => fn ($c) => $c['carga_horaria'] ? (int) $c['carga_horaria'] . ' h' : '-'],
        'abertas' => ['rotulo' => 'Turmas abertas', 'ordem' => 'abertas', 'classe' => 'text-center',
            'html' => fn ($c) => (string) (int) $c['turmas_abertas'], 'texto' => fn ($c) => (string) (int) $c['turmas_abertas']],
        'total' => ['rotulo' => 'Turmas (total)', 'ordem' => 'total', 'classe' => 'text-center',
            'html' => fn ($c) => (string) (int) $c['turmas_total'], 'texto' => fn ($c) => (string) (int) $c['turmas_total']],
        'situacao' => ['rotulo' => 'Situação', 'ordem' => 'situacao',
            'html' => fn ($c) => seloAtivo((bool) $c['ativo']), 'texto' => fn ($c) => $c['ativo'] ? 'Ativo' : 'Inativo'],
    ];
}

function colunasTelaReceber(PDO $pdo): array
{
    $vencida = fn ($c) => $c['status'] === 'pendente' && vencimentoEmAtraso($c['data_vencimento']);
    $status = fn ($c) => statusTelaParcela($c);
    $forma = fn ($c) => $c['forma_pagamento_id'] ? (string) meiosCobrancaForma($pdo, (int) $c['forma_pagamento_id'])['nome'] : '';
    return [
        'descricao' => ['rotulo' => 'Descrição', 'ordem' => 'descricao',
            'html' => function ($c) use ($pdo, $forma) {
                $html = e($c['descricao']);
                if ($nomeForma = $forma($c)) {
                    $html .= '<div class="small text-muted"><i class="bi bi-wallet2"></i> ' . e($nomeForma) . '</div>';
                }
                if ($selo = seloBancoParcela($pdo, (int) $c['id'])) {
                    $html .= '<div class="mt-1">' . $selo . '</div>';
                }
                return $html;
            },
            'texto' => fn ($c) => $c['descricao']],
        'aluno' => ['rotulo' => 'Aluno/Categoria', 'ordem' => 'aluno',
            'html' => fn ($c) => e($c['aluno_nome'] ?: $c['categoria_nome'] ?: '-'), 'texto' => fn ($c) => $c['aluno_nome'] ?: $c['categoria_nome'] ?: '-'],
        'turma' => ['rotulo' => 'Curso · turma', 'ordem' => 'turma', 'padrao' => false,
            'html' => fn ($c) => e($c['turma_nome'] ? $c['curso_nome'] . ' · ' . $c['turma_nome'] : '-'),
            'texto' => fn ($c) => $c['turma_nome'] ? $c['curso_nome'] . ' · ' . $c['turma_nome'] : '-'],
        'forma' => ['rotulo' => 'Forma de pagamento', 'ordem' => null, 'padrao' => false,
            'html' => fn ($c) => e($forma($c) ?: '-'), 'texto' => fn ($c) => $forma($c) ?: '-'],
        'vencimento' => ['rotulo' => 'Vencimento', 'ordem' => 'vencimento', 'classe' => 'text-nowrap',
            'html' => fn ($c) => '<span class="' . ($vencida($c) ? 'estoque-baixo' : '') . '">' . formatDate($c['data_vencimento']) . '</span>',
            'texto' => fn ($c) => formatDate($c['data_vencimento'])],
        'valor' => ['rotulo' => 'Valor', 'ordem' => 'valor', 'classe' => 'text-end text-nowrap',
            'html' => fn ($c) => formatMoney($c['valor'])
                . ($c['status'] === 'pendente' && $c['desconto_valor'] !== null
                    ? '<div class="small ' . ((float) $c['desconto_valor'] > 0 ? 'text-success' : 'text-muted') . '">'
                        . ((float) $c['desconto_valor'] > 0 ? '− ' . formatMoney($c['desconto_valor']) . ' até ' . formatDate($c['desconto_ate'] ?: $c['data_vencimento']) : 'sem desconto') . '</div>'
                    : ''),
            'texto' => fn ($c) => formatMoney($c['valor'])],
        'pago_em' => ['rotulo' => 'Pago em', 'ordem' => 'pago_em', 'classe' => 'text-nowrap',
            'html' => fn ($c) => $c['status'] === 'pago' && $c['data_recebimento'] ? formatDate($c['data_recebimento']) : '-',
            'texto' => fn ($c) => $c['status'] === 'pago' && $c['data_recebimento'] ? formatDate($c['data_recebimento']) : '-'],
        'valor_pago' => ['rotulo' => 'Valor pago', 'ordem' => 'valor_pago', 'classe' => 'text-end text-nowrap',
            'html' => fn ($c) => $c['status'] === 'pago' ? '<span class="text-success fw-semibold">' . formatMoney($c['valor_recebido'] ?? $c['valor']) . '</span>' : '-',
            'texto' => fn ($c) => $c['status'] === 'pago' ? formatMoney($c['valor_recebido'] ?? $c['valor']) : '-'],
        'status' => ['rotulo' => 'Status', 'ordem' => 'status',
            'html' => fn ($c) => '<span class="badge ' . contaStatusBadgeClass($status($c)) . '">' . contaStatusLabel($status($c)) . '</span>',
            'texto' => fn ($c) => contaStatusLabel($status($c))],
    ];
}

function colunasTelaPagar(): array
{
    $vencida = fn ($c) => $c['status'] === 'pendente' && vencimentoEmAtraso($c['data_vencimento']);
    return [
        'descricao' => ['rotulo' => 'Descrição', 'ordem' => 'descricao',
            'html' => fn ($c) => e($c['descricao'])
                . ($c['turma_id'] ? '<div class="small text-muted"><i class="bi bi-people"></i> <a href="/turmas/visualizar.php?id=' . (int) $c['turma_id'] . '">' . e($c['curso_nome'] . ' · ' . $c['turma_nome']) . '</a></div>' : ''),
            'texto' => fn ($c) => $c['descricao'] . ($c['turma_id'] ? ' (' . $c['curso_nome'] . ' · ' . $c['turma_nome'] . ')' : '')],
        'fornecedor' => ['rotulo' => 'Fornecedor/Categoria', 'ordem' => 'fornecedor',
            'html' => fn ($c) => e($c['fornecedor_nome'] ?: $c['categoria_nome'] ?: '-'), 'texto' => fn ($c) => $c['fornecedor_nome'] ?: $c['categoria_nome'] ?: '-'],
        'vencimento' => ['rotulo' => 'Vencimento', 'ordem' => 'vencimento', 'classe' => 'text-nowrap',
            'html' => fn ($c) => '<span class="' . ($vencida($c) ? 'estoque-baixo' : '') . '">' . formatDate($c['data_vencimento']) . '</span>',
            'texto' => fn ($c) => formatDate($c['data_vencimento'])],
        'valor' => ['rotulo' => 'Valor', 'ordem' => 'valor', 'classe' => 'text-end text-nowrap',
            'html' => fn ($c) => formatMoney($c['valor']), 'texto' => fn ($c) => formatMoney($c['valor'])],
        'pago_em' => ['rotulo' => 'Pago em', 'ordem' => 'pago_em', 'classe' => 'text-nowrap', 'padrao' => false,
            'html' => fn ($c) => $c['status'] === 'pago' && $c['data_pagamento'] ? formatDate($c['data_pagamento']) : '-',
            'texto' => fn ($c) => $c['status'] === 'pago' && $c['data_pagamento'] ? formatDate($c['data_pagamento']) : '-'],
        'status' => ['rotulo' => 'Status', 'ordem' => 'status',
            'html' => fn ($c) => '<span class="badge ' . contaStatusBadgeClass($vencida($c) ? 'vencido' : $c['status']) . '">' . contaStatusLabel($vencida($c) ? 'vencido' : $c['status']) . '</span>',
            'texto' => fn ($c) => contaStatusLabel($vencida($c) ? 'vencido' : $c['status'])],
    ];
}
