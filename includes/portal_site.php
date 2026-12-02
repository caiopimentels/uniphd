<?php

// Portal como site por módulos, montado pela operadora em Acadêmico ›
// Portal do aluno:
//   páginas -> Início, páginas criadas por ela (Sobre, Contato...) e as
//              telas do sistema (Cursos, Pagamentos...), que recebem blocos
//              antes e depois do próprio conteúdo
//   blocos  -> banner, vitrine de turmas, texto, imagem + texto, chamada
//              com botão, perguntas frequentes e as partes do aluno logado
//              (saudação, avisos, atalhos)
//   menu    -> itens do topo e links do rodapé, cada um para todo mundo,
//              só visitantes ou só alunos logados
// O site é o mesmo para quem entrou ou não; o que muda são os blocos e
// itens marcados "só alunos" / "só visitantes".

// Telas do sistema: chave => endereço.
function urlsTelasPortal(): array
{
    return [
        'inicio' => '/portal/index.php',
        'cursos' => '/portal/turmas.php',
        'turma' => null, // uma por curso: não entra no menu
        'meus_cursos' => '/portal/meus_cursos.php',
        'financeiro' => '/portal/financeiro.php',
        'calendario' => '/portal/calendario.php',
        'certificados' => '/portal/certificados.php',
    ];
}

function urlPaginaPortal(array $pagina): ?string
{
    if ($pagina['tipo'] === 'personalizada') {
        return '/portal/pagina.php?p=' . rawurlencode($pagina['slug']);
    }
    return urlsTelasPortal()[$pagina['chave']] ?? null;
}

// Telas do sistema escondidas pelo editor (portal_paginas.ativo = 0).
function telaPortalVisivel(string $chave): bool
{
    static $ocultas = null;
    if ($ocultas === null) {
        $ocultas = getDB()->query("SELECT chave FROM portal_paginas WHERE tipo = 'sistema' AND ativo = 0")->fetchAll(PDO::FETCH_COLUMN);
    }
    return !in_array($chave, $ocultas, true);
}

// Tela oculta: só abre na prévia do editor; os demais voltam para o início.
function exigirTelaPortal(string $chave): void
{
    if (!telaPortalVisivel($chave) && !emPreviaPortal()) {
        flash('warning', 'Esta página não está disponível.');
        redirect('/portal/index.php');
    }
}

function paginasPortal(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM portal_paginas ORDER BY FIELD(tipo, 'inicio', 'personalizada', 'sistema'), ordem, titulo")->fetchAll();
}

function buscarPaginaPortal(PDO $pdo, string $campo, $valor): ?array
{
    $coluna = ['id' => 'id', 'chave' => 'chave', 'slug' => 'slug'][$campo];
    $stmt = $pdo->prepare("SELECT * FROM portal_paginas WHERE {$coluna} = ?");
    $stmt->execute([$valor]);
    return $stmt->fetch() ?: null;
}

// "Sobre nós!" -> "sobre-nos"
function slugPortal(string $texto): string
{
    // Tabela própria: o iconv//TRANSLIT muda de servidor para servidor
    // (no macOS, "ó" vira "'o").
    $texto = strtr(mb_strtolower(trim($texto), 'UTF-8'), [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
    ]);
    return mb_substr(trim(preg_replace('/[^a-z0-9]+/', '-', $texto), '-'), 0, 80) ?: 'pagina';
}

/**
 * Quem está vendo: 'alunos' (logado) ou 'visitantes'. A secretaria, no
 * editor, pode pedir a prévia de um ou de outro (?previa=alunos).
 */
function publicoAtualPortal(): string
{
    $previa = $_GET['previa'] ?? '';
    if (in_array($previa, ['alunos', 'visitantes'], true) && usuarioLogado() && usuarioPodeGerenciarPortal()) {
        return $previa;
    }
    return alunoLogado() ? 'alunos' : 'visitantes';
}

function emPreviaPortal(): bool
{
    return isset($_GET['previa']) && usuarioLogado() && usuarioPodeGerenciarPortal();
}

// ---------------------------------------------------------------------
// Tipos de bloco
// ---------------------------------------------------------------------

/**
 * [rótulo, ícone, explicação, só faz sentido para aluno logado?]
 */
function tiposBlocoPortal(): array
{
    return [
        'destaque' => ['Abertura de vendas', 'bi-stars', 'Faixa grande no alto da página: foto de fundo, frase de impacto, botões (ver cursos, WhatsApp) e selos de destaque.', false],
        'banner' => ['Banner / promoção', 'bi-image', 'Uma imagem com link — ou várias, que passam sozinhas (carrossel).', false],
        'imagem_texto' => ['Imagem + texto', 'bi-layout-split', 'Foto de um lado; título, texto e botão do outro.', false],
        'chamada' => ['Chamada com botão', 'bi-megaphone', 'Faixa com uma frase de destaque e um botão ("Inscreva-se", "Fale no WhatsApp").', false],
        'turmas' => ['Vitrine de turmas', 'bi-grid-3x2-gap', 'Mostra sozinha as turmas com inscrição aberta.', false],
        'texto' => ['Texto / aviso', 'bi-card-text', 'Um título e um texto: apresentação, recado, aviso.', false],
        'diferenciais' => ['Diferenciais', 'bi-patch-check', 'Por que escolher vocês: vantagens com ícone, título e uma frase (prática, material incluso, parcelamento...).', false],
        'depoimentos' => ['Depoimentos', 'bi-chat-heart', 'Prints e fotos do que os alunos falam, em mosaico.', false],
        'faq' => ['Perguntas frequentes', 'bi-question-circle', 'Perguntas que abrem a resposta ao clicar.', false],
        'saudacao' => ['Saudação', 'bi-emoji-smile', 'Para o aluno: "Olá, Maria!". Para o visitante: o nome e a frase de boas-vindas do portal.', false],
        'avisos' => ['Avisos do aluno', 'bi-exclamation-triangle', 'Pagamento de inscrição pendente e parcelas vencidas do aluno.', true],
        'atalhos' => ['Atalhos do aluno', 'bi-grid', 'Botões para Meus cursos, Pagamentos, Calendário e Certificados.', true],
    ];
}

function largurasBlocoPortal(): array
{
    return ['inteira' => 'Largura inteira', 'metade' => 'Metade da largura', 'terco' => 'Um terço da largura'];
}

function alturasBlocoPortal(): array
{
    return ['baixa' => 'Baixa (faixa)', 'media' => 'Média', 'alta' => 'Alta'];
}

function publicosBlocoPortal(): array
{
    return ['todos' => 'Todo mundo', 'visitantes' => 'Só quem ainda não entrou', 'alunos' => 'Só alunos que entraram'];
}

// Ícones para os diferenciais (Bootstrap Icons): chave => rótulo.
function iconesDiferenciaisPortal(): array
{
    return [
        'bi-hand-index-thumb' => 'Prática', 'bi-journal-bookmark' => 'Material', 'bi-people' => 'Turma / pessoas', 'bi-mortarboard' => 'Formação',
        'bi-award' => 'Certificado', 'bi-patch-check' => 'Reconhecimento', 'bi-geo-alt' => 'Localização', 'bi-credit-card' => 'Pagamento',
        'bi-heart' => 'Cuidado', 'bi-stars' => 'Destaque', 'bi-lightning-charge' => 'Tecnologia', 'bi-chat-heart' => 'Acompanhamento',
        'bi-clock' => 'Horário', 'bi-shield-check' => 'Segurança', 'bi-gem' => 'Qualidade', 'bi-person-hearts' => 'Mulheres',
    ];
}

// Blocos de venda podem ter fundo escuro (o "jeitão" do site) ou claro.
function estilosBlocoPortal(): array
{
    return ['escuro' => 'Escuro, elegante', 'claro' => 'Claro'];
}

// Banner com várias imagens: quanto tempo cada uma fica e como troca.
function efeitosBannerPortal(): array
{
    return ['esmaecer' => 'Esmaecer (uma some e a outra aparece)', 'deslizar' => 'Deslizar para o lado', 'nenhum' => 'Sem efeito (troca direto)'];
}

function configBloco(array $bloco): array
{
    $config = json_decode((string) ($bloco['config'] ?? ''), true);
    return is_array($config) ? $config : [];
}

/**
 * Blocos de uma página (e região, nas telas do sistema). $paraExibir = só
 * o que aparece agora para quem está vendo (ligado, dentro das datas,
 * público certo); sem isso, todos (editor). Banners vêm com 'imagens'.
 */
function blocosPagina(PDO $pdo, int $paginaId, ?string $regiao = null, bool $paraExibir = true): array
{
    $sql = 'SELECT * FROM portal_blocos WHERE pagina_id = ?';
    $parametros = [$paginaId];
    if ($regiao) {
        $sql .= ' AND regiao = ?';
        $parametros[] = $regiao;
    }
    if ($paraExibir) {
        $sql .= " AND ativo = 1 AND (exibir_de IS NULL OR exibir_de <= CURDATE()) AND (exibir_ate IS NULL OR exibir_ate >= CURDATE())
                  AND publico IN ('todos', ?)";
        $parametros[] = publicoAtualPortal();
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY regiao, ordem, id');
    $stmt->execute($parametros);
    $blocos = $stmt->fetchAll();
    if ($paraExibir && rascunhosPortalAtivos()) {
        $blocos = aplicarRascunhosBlocos($blocos, $paginaId, $regiao);
    }

    if ($blocos) {
        $ids = array_column($blocos, 'id');
        $stmt = $pdo->prepare('SELECT * FROM portal_banner_imagens WHERE bloco_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY ordem, id');
        $stmt->execute($ids);
        $imagens = [];
        foreach ($stmt->fetchAll() as $img) {
            $imagens[$img['bloco_id']][] = $img;
        }
        $rascunhos = $paraExibir && rascunhosPortalAtivos() ? ($_SESSION['portal_rascunhos'] ?? []) : [];
        foreach ($blocos as &$bloco) {
            $bloco['imagens'] = $imagens[$bloco['id']] ?? [];
            // Prévia do editor: o enquadramento que está sendo arrastado.
            foreach ($bloco['imagens'] as &$img) {
                $img['enquadramento'] = $rascunhos[$bloco['id']]['enquadramentos'][$img['id']] ?? $img['enquadramento'] ?? null;
            }
            unset($img);
            $bloco['config'] = configBloco($bloco);
        }
        unset($bloco);
    }

    // Banner sem imagem não tem o que mostrar.
    return $paraExibir ? array_values(array_filter($blocos, fn ($b) => !in_array($b['tipo'], ['banner', 'depoimentos'], true) || $b['imagens'])) : $blocos;
}

// Abre espaço na ordem para inserir um bloco na posição pedida da região.
function ordemParaInserirBloco(PDO $pdo, int $paginaId, string $regiao, ?int $posicao): int
{
    $stmt = $pdo->prepare('SELECT id FROM portal_blocos WHERE pagina_id = ? AND regiao = ? ORDER BY ordem, id');
    $stmt->execute([$paginaId, $regiao]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $posicao = $posicao === null ? count($ids) : max(0, min(count($ids), $posicao));
    $atualiza = $pdo->prepare('UPDATE portal_blocos SET ordem = ? WHERE id = ?');
    foreach ($ids as $i => $id) {
        $atualiza->execute([($i < $posicao ? $i + 1 : $i + 2) * 10, $id]);
    }
    return ($posicao + 1) * 10;
}

// ---------------------------------------------------------------------
// Menu e rodapé
// ---------------------------------------------------------------------

/**
 * Itens do menu de um local. $paraExibir = só os visíveis para quem está
 * vendo, já com 'href' resolvido.
 */
function itensMenuPortal(PDO $pdo, string $local, bool $paraExibir = true): array
{
    $stmt = $pdo->prepare(
        'SELECT m.*, p.tipo AS pagina_tipo, p.chave AS pagina_chave, p.slug AS pagina_slug, p.titulo AS pagina_titulo, p.ativo AS pagina_ativa, p.publico AS pagina_publico
         FROM portal_menu m LEFT JOIN portal_paginas p ON p.id = m.pagina_id WHERE m.local = ? ORDER BY m.ordem, m.id'
    );
    $stmt->execute([$local]);
    $itens = [];
    $publico = publicoAtualPortal();
    foreach ($stmt->fetchAll() as $item) {
        $item['href'] = $item['pagina_id']
            ? urlPaginaPortal(['tipo' => $item['pagina_tipo'], 'chave' => $item['pagina_chave'], 'slug' => $item['pagina_slug']])
            : $item['url'];
        if ($paraExibir) {
            if (!$item['ativo'] || !$item['href'] || ($item['pagina_id'] && !$item['pagina_ativa'])) {
                continue;
            }
            if ($item['publico'] !== 'todos' && $item['publico'] !== $publico) {
                continue;
            }
        }
        $itens[] = $item;
    }
    return $itens;
}

function redesSociaisPortal(): array
{
    return [
        'instagram' => ['Instagram', 'bi-instagram'],
        'facebook' => ['Facebook', 'bi-facebook'],
        'youtube' => ['YouTube', 'bi-youtube'],
        'tiktok' => ['TikTok', 'bi-tiktok'],
        'linkedin' => ['LinkedIn', 'bi-linkedin'],
    ];
}

function redesConfiguradasPortal(array $config): array
{
    $redes = json_decode((string) ($config['portal_redes'] ?? ''), true);
    return array_filter(is_array($redes) ? $redes : [], fn ($url, $rede) => isset(redesSociaisPortal()[$rede]) && preg_match('#^https?://#i', (string) $url), ARRAY_FILTER_USE_BOTH);
}

/**
 * O que aparece no rodapé do portal, item a item. Sem escolha salva: segue a
 * chave antiga (contatos ligados/desligados), com o WhatsApp só no botão
 * flutuante (o link no rodapé repetia o mesmo contato).
 */
function itensRodapePortal(array $config): array
{
    $contatos = !empty($config['portal_rodape_contatos']);
    $padrao = ['endereco' => $contatos, 'telefone' => $contatos, 'email' => $contatos, 'whatsapp' => false, 'whatsapp_flutuante' => true];
    $salvo = json_decode((string) ($config['portal_rodape_itens'] ?? ''), true);
    if (!is_array($salvo)) {
        return $padrao;
    }
    foreach ($padrao as $chave => $valor) {
        $padrao[$chave] = (bool) ($salvo[$chave] ?? $valor);
    }
    return $padrao;
}

function opcoesRodapePortal(): array
{
    return [
        'endereco' => ['Endereço', 'bi-geo-alt'],
        'telefone' => ['Telefone', 'bi-telephone'],
        'email' => ['E-mail', 'bi-envelope'],
        'whatsapp' => ['Link do WhatsApp no rodapé', 'bi-whatsapp'],
        'whatsapp_flutuante' => ['Botão flutuante do WhatsApp (canto da tela)', 'bi-chat-dots'],
    ];
}

// ---------------------------------------------------------------------
// Modelo de página inicial de vendas
// ---------------------------------------------------------------------

// Copia uma imagem do site de teste (public/site/site/assets/img) para
// uploads/portal, para o bloco ter o próprio arquivo. Sem a imagem: null.
function copiarImagemModeloPortal(string $arquivo): ?string
{
    $origem = BASE_PATH . '/public/site/site/assets/img/' . basename($arquivo);
    if (!is_file($origem) || problemaPastaUpload(pastaUploadsPortal())) {
        return null;
    }
    $nome = 'modelo-' . pathinfo($arquivo, PATHINFO_FILENAME) . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . pathinfo($arquivo, PATHINFO_EXTENSION);
    return @copy($origem, pastaUploadsPortal() . '/' . $nome) ? '/uploads/portal/' . $nome : null;
}

/**
 * Monta o Início voltado para venda com o conteúdo do site da UniPHD:
 * depois dos blocos que já existem (banner, turmas), diferenciais,
 * pós-graduação, prática, a UniPHD e a chamada final. Sem abertura: o
 * portal vem depois do site principal, que já faz essa apresentação. Tudo
 * só para visitantes (o aluno logado continua vendo a área dele) e
 * editável depois, bloco a bloco. Retorna quantos blocos criou.
 */
function montarInicioVendasPortal(PDO $pdo): int
{
    $inicio = buscarPaginaPortal($pdo, 'chave', 'inicio');
    $config = buscarConfiguracoes($pdo);
    $linkZap = linkWhatsapp($config['whatsapp_numero'] ?? '', 'Olá! Vi o portal da UniPHD e quero saber das próximas turmas.');
    $blocos = [
        ['diferenciais', 'Uma formação pensada para você', [
            'etiqueta' => 'Por que a UniPHD', 'estilo' => 'escuro',
            'texto' => 'Da primeira aula à sua especialização: conhecimento, prática e acompanhamento em Guanambi.',
            'botao_texto' => 'Escolher meu curso', 'botao_link' => '/portal/turmas.php',
            'itens' => [
                ['icone' => 'bi-hand-index-thumb', 'titulo' => 'Mais de 70% de prática', 'texto' => 'Mais de 70% da carga horária é prática, preparando você para o mercado desde o início.'],
                ['icone' => 'bi-people', 'titulo' => 'Aulas 100% presenciais', 'texto' => 'Aprendizado presencial e contato direto com pacientes-modelo.'],
                ['icone' => 'bi-mortarboard', 'titulo' => 'Mestres e doutores', 'texto' => 'Corpo docente formado por mestres e doutores experientes na área.'],
                ['icone' => 'bi-journal-bookmark', 'titulo' => 'Material didático incluso', 'texto' => 'E suporte contínuo durante todo o curso.'],
                ['icone' => 'bi-gem', 'titulo' => 'Vagas limitadas', 'texto' => 'Porque acreditamos em qualidade, não em quantidade.'],
                ['icone' => 'bi-credit-card', 'titulo' => 'Até 14x no boleto', 'texto' => 'Pagamento facilitado, com desconto para pagamento em dia.'],
                ['icone' => 'bi-patch-check', 'titulo' => 'Pós reconhecida pelo MEC', 'texto' => 'Certificação válida em todo o território nacional.'],
                ['icone' => 'bi-geo-alt', 'titulo' => 'Perto de você', 'texto' => 'Especialização em Guanambi, sem precisar viajar para outras regiões.'],
            ],
        ], null],
        ['imagem_texto', 'Pós-graduação em Estética Avançada', [
            'etiqueta' => 'Pós-graduação', 'estilo' => 'escuro', 'lado' => 'esquerda',
            'texto' => 'Uma formação 100% presencial em Guanambi, com mais de 70% de carga horária prática para aprofundar sua atuação em estética.',
            'selos' => ['Reconhecida pelo MEC', 'Mais de 70% de carga horária prática', 'Toxina botulínica, preenchedores, fios de PDO, peelings e mais'],
            'botao_texto' => 'Ver turmas abertas', 'botao_link' => '/portal/turmas.php',
            'imagem' => 'pos.webp',
        ], null],
        ['imagem_texto', 'Você aprende fazendo', [
            'etiqueta' => 'A experiência', 'estilo' => 'claro', 'lado' => 'direita',
            'texto' => "Estética é sobre pessoas: olhar para cada rosto, compreender suas particularidades e cuidar com conhecimento.\nNa UniPHD você aprende com orientação presencial, pacientes-modelo e acompanhamento próximo durante toda a formação.",
            'imagem' => 'pratica.webp',
        ], null],
        ['imagem_texto', 'Conhecimento com propósito', [
            'etiqueta' => 'A UniPHD', 'estilo' => 'claro', 'lado' => 'esquerda',
            'texto' => 'A UniPHD Cursos é uma instituição de educação profissional em Guanambi, Bahia, dedicada à pós-graduação, ao aperfeiçoamento e às capacitações nas áreas da saúde e estética avançada. Nosso propósito é apoiar o seu desenvolvimento profissional com conhecimento especializado e vivência prática.',
            'imagem' => 'fundadora.webp',
        ], null],
        ['chamada', 'Vamos falar do seu futuro?', [
            'texto' => 'Escolha seu curso e garanta sua vaga — ou tire suas dúvidas com a secretaria.',
            'botao_texto' => $linkZap ? 'Falar no WhatsApp' : 'Ver cursos e turmas', 'botao_link' => $linkZap ?: '/portal/turmas.php', 'nova_aba' => (bool) $linkZap,
        ], null],
    ];

    $criados = 0;
    $insere = $pdo->prepare(
        "INSERT INTO portal_blocos (pagina_id, regiao, tipo, titulo, largura, altura, publico, ativo, config, ordem) VALUES (?, 'topo', ?, ?, 'inteira', 'media', 'visitantes', 1, ?, ?)"
    );
    foreach ($blocos as [$tipo, $titulo, $conf, $posicao]) {
        if (!empty($conf['imagem'])) {
            $conf['imagem'] = copiarImagemModeloPortal($conf['imagem']);
        }
        $ordem = ordemParaInserirBloco($pdo, (int) $inicio['id'], 'topo', $posicao);
        $insere->execute([$inicio['id'], $tipo, $titulo, json_encode(array_filter($conf, fn ($v) => $v !== null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $ordem]);
        $criados++;
    }
    return $criados;
}

// ---------------------------------------------------------------------
// Editor visual: aparência de cada bloco, rascunhos e aparência geral
// ---------------------------------------------------------------------

/** Opções de "Aparência do bloco" (config['visual'] de qualquer bloco). */
function opcoesVisualBloco(): array
{
    return [
        'fundo' => ['' => 'Sem fundo (como está)', 'suave' => 'Caixa suave', 'escuro' => 'Faixa mais escura', 'destaque' => 'Cor de destaque (dourado)', 'cor' => 'Uma cor que eu escolher', 'imagem' => 'Imagem de fundo'],
        'espaco' => ['compacto' => 'Pouco', 'normal' => 'Normal', 'amplo' => 'Bastante'],
        'alinhar' => ['esquerda' => 'À esquerda', 'centro' => 'No centro'],
    ];
}

// Cor clara? (para escolher texto escuro ou claro em cima dela)
function corEhClaraPortal(string $hex): bool
{
    if (!preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m)) {
        return false;
    }
    [$r, $g, $b] = array_map(fn ($c) => hexdec($c) / 255, [$m[1], $m[2], $m[3]]);
    $lin = fn ($c) => $c <= .03928 ? $c / 12.92 : (($c + .055) / 1.055) ** 2.4;
    return .2126 * $lin($r) + .7152 * $lin($g) + .0722 * $lin($b) > .35;
}

/** Visual do bloco com os padrões preenchidos. */
function visualBloco(array $config): array
{
    $v = is_array($config['visual'] ?? null) ? $config['visual'] : [];
    $opcoes = opcoesVisualBloco();
    return [
        'fundo' => array_key_exists($v['fundo'] ?? '', $opcoes['fundo']) ? (string) ($v['fundo'] ?? '') : '',
        'cor' => preg_match('/^#[0-9a-f]{6}$/i', (string) ($v['cor'] ?? '')) ? $v['cor'] : '#0a3240',
        'imagem' => (string) ($v['imagem'] ?? ''),
        'escurecer' => max(0, min(90, (int) ($v['escurecer'] ?? 55))),
        'ponta' => !empty($v['ponta']),
        'espaco' => array_key_exists($v['espaco'] ?? '', $opcoes['espaco']) ? $v['espaco'] : 'normal',
        'alinhar' => array_key_exists($v['alinhar'] ?? '', $opcoes['alinhar']) ? $v['alinhar'] : 'esquerda',
        'animar' => !array_key_exists('animar', $v) || !empty($v['animar']),
    ];
}

/** Classes e estilo do <section> do bloco, conforme o visual escolhido. */
function atributosVisualBloco(array $bloco): array
{
    $v = visualBloco($bloco['config'] ?? []);
    $classes = ['vis-espaco-' . $v['espaco']];
    $estilo = '';
    if ($v['fundo'] !== '') {
        $classes[] = 'vis-fundo';
        $classes[] = 'vis-fundo-' . $v['fundo'];
        if ($v['fundo'] === 'cor') {
            $estilo .= '--vis-cor:' . $v['cor'] . ';';
            $classes[] = corEhClaraPortal($v['cor']) ? 'vis-texto-escuro' : 'vis-texto-claro';
        }
        if ($v['fundo'] === 'imagem' && $v['imagem'] !== '') {
            $estilo .= "--vis-imagem:url('" . str_replace(["'", '"', '(', ')'], '', $v['imagem']) . "');--vis-escurecer:" . ($v['escurecer'] / 100) . ';';
        }
        if ($v['ponta'] && ($bloco['largura'] ?? 'inteira') === 'inteira') {
            $classes[] = 'vis-ponta';
        }
    }
    if ($v['alinhar'] === 'centro') {
        $classes[] = 'vis-centro';
    }
    if (!$v['animar']) {
        $classes[] = 'sem-animacao';
    }
    return [implode(' ', $classes), $estilo];
}

// Rascunhos do editor visual: o que está sendo digitado aparece na prévia
// antes de salvar. Ficam na sessão de quem edita e só valem na prévia do
// editor (?previa=...&editor=1) — o site de verdade nunca vê.
function rascunhosPortalAtivos(): bool
{
    return emPreviaPortal() && isset($_GET['editor']);
}

function guardarRascunhoBloco(string $chave, array $bloco): void
{
    $_SESSION['portal_rascunhos'][$chave] = $bloco;
}

function descartarRascunhosPortal(): void
{
    unset($_SESSION['portal_rascunhos'], $_SESSION['portal_aparencia_rascunho']);
}

/** Aplica os rascunhos (blocos alterados e um bloco novo) à lista da prévia. */
function aplicarRascunhosBlocos(array $blocos, int $paginaId, ?string $regiao): array
{
    $rascunhos = $_SESSION['portal_rascunhos'] ?? [];
    if (!$rascunhos) {
        return $blocos;
    }
    foreach ($blocos as &$bloco) {
        if (isset($rascunhos[$bloco['id']])) {
            $bloco = array_merge($bloco, $rascunhos[$bloco['id']], ['id' => $bloco['id'], 'tipo' => $bloco['tipo']]);
        }
    }
    unset($bloco);
    $novo = $rascunhos['novo'] ?? null;
    if ($novo && (int) $novo['pagina_id'] === $paginaId && (!$regiao || $novo['regiao'] === $regiao)) {
        $novo['id'] = 0;
        $novo['imagens'] = [];
        // Entra na posição pedida dentro da região dele.
        $posicao = $novo['posicao'] ?? null;
        $indice = count($blocos);
        $naRegiao = 0;
        foreach ($blocos as $i => $b) {
            if ($b['regiao'] === $novo['regiao']) {
                if ($posicao !== null && $naRegiao === (int) $posicao) {
                    $indice = $i;
                    break;
                }
                $naRegiao++;
                $indice = $i + 1;
            }
        }
        array_splice($blocos, $indice, 0, [$novo]);
    }
    return $blocos;
}

// ---- Aparência geral do portal (Portal › Editor visual › Aparência)

function temasFundoPortal(): array
{
    return ['#031820' => 'Petróleo (o do site)', '#101418' => 'Grafite', '#24101a' => 'Vinho', '#0c1d17' => 'Verde-noite', '#0b1430' => 'Azul-noite', '#1d1410' => 'Chocolate'];
}

function coresDestaquePortal(): array
{
    return ['' => 'Dourado (da cor do sistema)', '#e8b4c4' => 'Rosé', '#e7d3a6' => 'Champagne', '#f1ece2' => 'Pérola', '#a8e6cf' => 'Menta', '#c9b6f2' => 'Lavanda'];
}

function fontesTituloPortal(): array
{
    return ['Manrope' => 'Manrope (a do site)', 'Playfair Display' => 'Playfair Display (clássica, com serifa)', 'Cormorant Garamond' => 'Cormorant (elegante, fina)',
        'DM Serif Display' => 'DM Serif (sofisticada)', 'Montserrat' => 'Montserrat (moderna)', 'Poppins' => 'Poppins (arredondada)'];
}

function fontesTextoPortal(): array
{
    return ['Figtree' => 'Figtree (a do site)', 'Inter' => 'Inter', 'DM Sans' => 'DM Sans', 'Lato' => 'Lato', 'Nunito Sans' => 'Nunito Sans'];
}

function botoesPortal(): array
{
    return ['3' => 'Cantos retos', '8' => 'Cantos suaves', '999' => 'Bem redondos'];
}

/** Aparência salva (ou o rascunho, na prévia do editor), com os padrões. */
function aparenciaPortal(array $config): array
{
    $salva = json_decode((string) ($config['portal_aparencia'] ?? ''), true);
    $a = is_array($salva) ? $salva : [];
    if (rascunhosPortalAtivos() && is_array($_SESSION['portal_aparencia_rascunho'] ?? null)) {
        $a = $_SESSION['portal_aparencia_rascunho'];
    }
    return normalizarAparenciaPortal($a);
}

function normalizarAparenciaPortal(array $a): array
{
    $cor = fn ($c) => preg_match('/^#[0-9a-f]{6}$/i', (string) $c) ? strtolower($c) : null;
    $fundo = $cor($a['fundo'] ?? null) ?? '#031820';
    // O tema é escuro: fundo claro demais deixaria o texto ilegível.
    if (corEhClaraPortal($fundo) || array_sum(sscanf($fundo, '#%02x%02x%02x')) > 230) {
        $fundo = '#031820';
    }
    return [
        'fundo' => $fundo,
        'destaque' => $cor($a['destaque'] ?? null) ?? '',
        'fonte_titulo' => array_key_exists($a['fonte_titulo'] ?? '', fontesTituloPortal()) ? $a['fonte_titulo'] : 'Manrope',
        'fonte_texto' => array_key_exists($a['fonte_texto'] ?? '', fontesTextoPortal()) ? $a['fonte_texto'] : 'Figtree',
        'botao' => array_key_exists((string) ($a['botao'] ?? ''), botoesPortal()) ? (string) $a['botao'] : '8',
        'topo' => ($a['topo'] ?? '') === 'claro' ? 'claro' : 'escuro',
        'largura' => ($a['largura'] ?? '') === 'larga' ? 'larga' : 'normal',
        'animacoes' => !array_key_exists('animacoes', $a) || !empty($a['animacoes']),
    ];
}

/** Endereço do Google Fonts com as duas fontes escolhidas. */
function urlFontesPortal(array $aparencia): string
{
    $familias = array_unique([$aparencia['fonte_titulo'], $aparencia['fonte_texto']]);
    return 'https://fonts.googleapis.com/css2?' . implode('&', array_map(fn ($f) => 'family=' . str_replace(' ', '+', $f) . ':wght@400;500;600;700', $familias)) . '&display=swap';
}

/** Variáveis CSS da aparência (vão no <head> do portal). */
function cssAparenciaPortal(array $a): string
{
    $vars = [
        '--fundo' => $a['fundo'],
        '--fonte-titulo' => "'" . $a['fonte_titulo'] . "', system-ui, sans-serif",
        '--fonte-texto' => "'" . $a['fonte_texto'] . "', system-ui, sans-serif",
        '--raio-botao' => $a['botao'] . 'px',
        '--largura' => $a['largura'] === 'larga' ? '1400px' : '1200px',
    ];
    // Outro fundo: as caixas e faixas saem dele, um pouco mais claras.
    if ($a['fundo'] !== '#031820') {
        $vars['--fundo-2'] = 'color-mix(in oklab, ' . $a['fundo'] . ' 90%, #fff)';
        $vars['--surface'] = 'color-mix(in oklab, ' . $a['fundo'] . ' 94%, #fff)';
        $vars['--surface-2'] = 'color-mix(in oklab, ' . $a['fundo'] . ' 87%, #fff)';
    }
    if ($a['destaque'] !== '') {
        $vars['--ouro'] = $a['destaque'];
    }
    $vars['--ouro-texto'] = $a['fundo'];
    return ':root{' . implode('', array_map(fn ($k, $v) => $k . ':' . $v . ';', array_keys($vars), $vars)) . '}';
}

// ---- Enquadramento de imagens (arrastar a foto para escolher o que aparece)

/** "x,y,zoom" válido (x/y 0–100, zoom 1–3) ou null (= centro, sem zoom). */
function normalizarEnquadramento(?string $valor): ?string
{
    if (!preg_match('/^\s*([\d.]+)\s*,\s*([\d.]+)\s*(?:,\s*([\d.]+))?\s*$/', (string) $valor, $m)) {
        return null;
    }
    $x = max(0, min(100, round((float) $m[1], 1)));
    $y = max(0, min(100, round((float) $m[2], 1)));
    $zoom = max(1, min(3, round((float) ($m[3] ?? 1), 2)));
    return ($x == 50 && $y == 50 && $zoom == 1) ? null : "{$x},{$y},{$zoom}";
}

/** Estilo CSS da imagem (object-fit: cover) para mostrar a parte escolhida. */
function estiloEnquadramento(?string $valor): string
{
    $valor = normalizarEnquadramento($valor);
    if (!$valor) {
        return '';
    }
    [$x, $y, $zoom] = explode(',', $valor);
    return "object-position:{$x}% {$y}%;transform-origin:{$x}% {$y}%;" . ($zoom != 1 ? "scale:{$zoom};" : '');
}

/** Proporção do banner no site (mesma do portal.css), para o editor. */
function proporcoesBannerPortal(): array
{
    return [
        'inteira' => ['baixa' => '6 / 1', 'media' => '3 / 1', 'alta' => '2 / 1'],
        'metade' => ['baixa' => '3 / 1', 'media' => '16 / 9', 'alta' => '4 / 5'],
        'terco' => ['baixa' => '3 / 1', 'media' => '16 / 9', 'alta' => '4 / 5'],
    ];
}
