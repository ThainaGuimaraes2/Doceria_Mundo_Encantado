<?php
session_start();
require_once "./config/database.php";

function h($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

if (!isset($_SESSION['carrinho']) || !is_array($_SESSION['carrinho'])) {
    $_SESSION['carrinho'] = [];
}

if (empty($_SESSION['token_pedido'])) {
    $_SESSION['token_pedido'] = bin2hex(random_bytes(32));
}

$token = $_SESSION['token_pedido'];
$erro = '';
$mensagem = $_SESSION['mensagem_carrinho'] ?? '';
unset($_SESSION['mensagem_carrinho']);

// Busca somente os produtos que continuam disponíveis para venda.
$stmt = $pdo->query(
    "SELECT id_produto, nome, preco, imagem_url
     FROM produto
     WHERE disponivel = 1
     ORDER BY nome ASC"
);
$produtos = $stmt->fetchAll(PDO::FETCH_ASSOC);

$produtosPorId = [];
foreach ($produtos as $produto) {
    $produtosPorId[(int)$produto['id_produto']] = $produto;
}

// Remove do carrinho itens desativados enquanto o cliente estava com a página aberta.
$itensIndisponiveis = [];
foreach ($_SESSION['carrinho'] as $idCarrinho => $quantidadeCarrinho) {
    $idCarrinho = (int)$idCarrinho;
    if (!isset($produtosPorId[$idCarrinho])) {
        unset($_SESSION['carrinho'][$idCarrinho]);
        $itensIndisponiveis[] = $idCarrinho;
    }
}
if (!empty($itensIndisponiveis)) {
    $mensagem = 'Um ou mais produtos do seu carrinho ficaram indisponíveis e foram removidos.';
}

// Busca as descrições das receitas vinculadas aos produtos.
$stmtReceitas = $pdo->query(
    "SELECT id_produto, nome_receita, descricao
     FROM receita
     WHERE descricao IS NOT NULL
       AND TRIM(descricao) <> ''
     ORDER BY nome_receita ASC"
);

$receitasPorProduto = [];
foreach ($stmtReceitas->fetchAll(PDO::FETCH_ASSOC) as $receita) {
    $id = (int)$receita['id_produto'];
    $receitasPorProduto[$id][] = $receita;
}

// Busca os produtos mais vendidos com base nas quantidades dos pedidos.
$stmtMaisVendidos = $pdo->query(
    "SELECT p.id_produto, p.nome, p.preco, p.imagem_url,
            SUM(ip.quantidade) AS total_vendido
     FROM itens_pedido ip
     INNER JOIN produto p ON p.id_produto = ip.id_produto
     WHERE p.disponivel = 1
     GROUP BY p.id_produto, p.nome, p.preco, p.imagem_url
     ORDER BY total_vendido DESC, p.nome ASC
     LIMIT 8"
);
$produtosMaisVendidos = $stmtMaisVendidos->fetchAll(PDO::FETCH_ASSOC);

// Processa as ações do carrinho.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenRecebido = (string)($_POST['token'] ?? '');

    if (!hash_equals($token, $tokenRecebido)) {
        $erro = 'Sua sessão expirou. Atualize a página e tente novamente.';
    } else {
        // Adicionar produto.
        if (isset($_POST['adicionar_carrinho'])) {
            $idProduto = filter_var(
                $_POST['id_produto'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$idProduto || !isset($produtosPorId[$idProduto])) {
                $erro = 'Produto não encontrado.';
            } else {
                $quantidadeAtual = (int)($_SESSION['carrinho'][$idProduto] ?? 0);

                if ($quantidadeAtual >= 99) {
                    $erro = 'Limite máximo de 99 unidades por produto.';
                } else {
                    $_SESSION['carrinho'][$idProduto] = $quantidadeAtual + 1;
                    $_SESSION['mensagem_carrinho'] = 'Produto adicionado ao carrinho!';
                    header("Location: cardapio.php#carrinho");
                    exit;
                }
            }
        }

        // Atualizar quantidades.
        elseif (isset($_POST['atualizar_carrinho'])) {
            $quantidades = $_POST['quantidades'] ?? [];

            if (is_array($quantidades)) {
                foreach ($quantidades as $id => $quantidade) {
                    $id = filter_var($id, FILTER_VALIDATE_INT);
                    $quantidade = filter_var($quantidade, FILTER_VALIDATE_INT);

                    if (!$id || !isset($produtosPorId[$id])) {
                        continue;
                    }

                    if (!$quantidade || $quantidade < 1) {
                        unset($_SESSION['carrinho'][$id]);
                    } else {
                        $_SESSION['carrinho'][$id] = min((int)$quantidade, 99);
                    }
                }
            }

            $_SESSION['mensagem_carrinho'] = 'Carrinho atualizado!';
            header("Location: cardapio.php#carrinho");
            exit;
        }

        // Remover produto.
        elseif (isset($_POST['remover_produto'])) {
            $idProduto = filter_var(
                $_POST['id_produto'] ?? null,
                FILTER_VALIDATE_INT
            );

            if ($idProduto) {
                unset($_SESSION['carrinho'][(int)$idProduto]);
            }

            $_SESSION['mensagem_carrinho'] = 'Produto removido do carrinho.';
            header("Location: cardapio.php#carrinho");
            exit;
        }

        // Refazer um pedido anterior.
        elseif (isset($_POST['refazer_pedido'])) {
            if (
                !isset($_SESSION['tipo'], $_SESSION['id']) ||
                $_SESSION['tipo'] !== 'cliente'
            ) {
                header("Location: login.php");
                exit;
            }

            $idPedidoAntigo = filter_var(
                $_POST['id_pedido'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$idPedidoAntigo) {
                $erro = 'Pedido inválido.';
            } else {
                try {
                    // Confirma que o pedido pertence ao cliente logado.
                    $consultaPedido = $pdo->prepare(
                        "SELECT id_pedidos, id_produto, quantidade_produto
                         FROM PEDIDOS
                         WHERE id_pedidos = ?
                           AND id_clientes = ?"
                    );
                    $consultaPedido->execute([
                        $idPedidoAntigo,
                        $_SESSION['id']
                    ]);
                    $pedidoAntigo = $consultaPedido->fetch(PDO::FETCH_ASSOC);

                    if (!$pedidoAntigo) {
                        throw new Exception('Pedido não encontrado.');
                    }

                    // Busca os produtos do pedido antigo.
                    $consultaItens = $pdo->prepare(
                        "SELECT id_produto, quantidade
                         FROM itens_pedido
                         WHERE id_pedidos = ?"
                    );
                    $consultaItens->execute([$idPedidoAntigo]);
                    $itensAntigos = $consultaItens->fetchAll(PDO::FETCH_ASSOC);

                    // Compatibilidade com pedidos antigos de apenas um produto.
                    if (
                        empty($itensAntigos) &&
                        !empty($pedidoAntigo['id_produto'])
                    ) {
                        $itensAntigos[] = [
                            'id_produto' => $pedidoAntigo['id_produto'],
                            'quantidade' => max(
                                1,
                                (int)$pedidoAntigo['quantidade_produto']
                            )
                        ];
                    }

                    if (empty($itensAntigos)) {
                        throw new Exception(
                            'Não foram encontrados produtos nesse pedido.'
                        );
                    }

                    $adicionados = 0;

                    foreach ($itensAntigos as $itemAntigo) {
                        $id = (int)$itemAntigo['id_produto'];
                        $quantidade = (int)$itemAntigo['quantidade'];

                        // Só adiciona produtos que ainda existem.
                        if (
                            isset($produtosPorId[$id]) &&
                            $quantidade > 0
                        ) {
                            $atual = (int)($_SESSION['carrinho'][$id] ?? 0);
                            $_SESSION['carrinho'][$id] = min(
                                $atual + $quantidade,
                                99
                            );
                            $adicionados++;
                        }
                    }

                    if ($adicionados === 0) {
                        throw new Exception(
                            'Os produtos desse pedido não estão mais disponíveis.'
                        );
                    }

                    $_SESSION['mensagem_carrinho'] =
                        'Pedido anterior adicionado ao seu carrinho! Confira as quantidades antes de finalizar.';
                    header("Location: cardapio.php#carrinho");
                    exit;
                } catch (Throwable $e) {
                    error_log($e->getMessage());
                    $erro = $e->getMessage();
                }
            }
        }

        // Finalizar compra.
        elseif (isset($_POST['finalizar_pedido'])) {
            if (
                !isset($_SESSION['tipo'], $_SESSION['id']) ||
                $_SESSION['tipo'] !== 'cliente'
            ) {
                $_SESSION['mensagem_login'] =
                    'Entre na sua conta para finalizar seu pedido.';
                header("Location: login.php");
                exit;
            }

            if (empty($_SESSION['carrinho'])) {
                $erro = 'Seu carrinho está vazio.';
            } else {
                $formas = [
                    'pix' => 'Pix (após confirmação do pedido)',
                    'dinheiro_retirada' => 'Dinheiro na retirada',
                    'debito_retirada' => 'Cartão de débito na retirada',
                    'credito_retirada' => 'Cartão de crédito na retirada'
                ];

                $forma = (string)($_POST['forma_pagamento'] ?? '');

                if (!isset($formas[$forma])) {
                    $erro = 'Selecione uma forma de pagamento.';
                } else {
                    try {
                        $pdo->beginTransaction();

                        $itens = [];
                        $valorTotal = 0;

                        // Consulta novamente os preços no banco.
                        foreach ($_SESSION['carrinho'] as $id => $quantidade) {
                            $id = (int)$id;
                            $quantidade = (int)$quantidade;

                            $consulta = $pdo->prepare(
                                "SELECT id_produto, nome, preco
                                 FROM produto
                                 WHERE id_produto = ?
                                   AND disponivel = 1
                                 FOR UPDATE"
                            );
                            $consulta->execute([$id]);
                            $produto = $consulta->fetch(PDO::FETCH_ASSOC);

                            if (!$produto || $quantidade < 1 || $quantidade > 99) {
                                throw new Exception(
                                    "Um produto do carrinho não está mais disponível."
                                );
                            }

                            $preco = (float)$produto['preco'];
                            $subtotal = $preco * $quantidade;

                            $itens[] = [
                                'id_produto' => (int)$produto['id_produto'],
                                'quantidade' => $quantidade,
                                'preco' => $preco,
                                'subtotal' => $subtotal
                            ];

                            $valorTotal += $subtotal;
                        }

                        if (empty($itens)) {
                            throw new Exception('Não existem produtos válidos no carrinho.');
                        }

                        // Cria um único pedido para todos os produtos.
                        $insertPedido = $pdo->prepare(
                            "INSERT INTO PEDIDOS
                             (id_clientes, id_produto, data, valor_total,
                              status, quantidade_produto)
                             VALUES (?, NULL, CURDATE(), ?, 'Pendente', 'Vários')"
                        );

                        $insertPedido->execute([
                            $_SESSION['id'],
                            number_format($valorTotal, 2, '.', '')
                        ]);

                        $idPedido = (int)$pdo->lastInsertId();

                        // Registra cada produto no mesmo pedido.
                        $insertItem = $pdo->prepare(
                            "INSERT INTO itens_pedido
                             (id_pedidos, id_produto, quantidade,
                              preco_unitario, subtotal)
                             VALUES (?, ?, ?, ?, ?)"
                        );

                        foreach ($itens as $item) {
                            $insertItem->execute([
                                $idPedido,
                                $item['id_produto'],
                                $item['quantidade'],
                                number_format($item['preco'], 2, '.', ''),
                                number_format($item['subtotal'], 2, '.', '')
                            ]);
                        }

                        // Registra uma forma de pagamento para o pedido.
                        $codigoPagamento = random_int(100000, 999999);

                        $insertPagamento = $pdo->prepare(
                            "INSERT INTO pagamento
                             (id_pedidos, forma_de_pagamento, data, codigo_pagamento)
                             VALUES (?, ?, CURDATE(), ?)"
                        );

                        $insertPagamento->execute([
                            $idPedido,
                            $formas[$forma],
                            $codigoPagamento
                        ]);

                        $pdo->commit();

                        $_SESSION['carrinho'] = [];

                        header("Location: meus_pedidos.php?sucesso=1");
                        exit;

                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        error_log($e->getMessage());
                        $erro = 'Não foi possível registrar seu pedido. Tente novamente.';
                    }
                }
            }
        }
    }
}

// Monta os itens do carrinho e calcula o total.
$itensCarrinho = [];
$totalCarrinho = 0;

foreach ($_SESSION['carrinho'] as $id => $quantidade) {
    $id = (int)$id;
    $quantidade = (int)$quantidade;

    if (!isset($produtosPorId[$id]) || $quantidade < 1) {
        continue;
    }

    $produto = $produtosPorId[$id];
    $subtotal = (float)$produto['preco'] * $quantidade;

    $itensCarrinho[] = [
        'produto' => $produto,
        'quantidade' => $quantidade,
        'subtotal' => $subtotal
    ];

    $totalCarrinho += $subtotal;
}

// Busca os pedidos anteriores do cliente.
$pedidosAnteriores = [];

if (
    isset($_SESSION['tipo'], $_SESSION['id']) &&
    $_SESSION['tipo'] === 'cliente'
) {
    $consultaHistorico = $pdo->prepare(
        "SELECT id_pedidos, data, valor_total, status,
                id_produto, quantidade_produto
         FROM PEDIDOS
         WHERE id_clientes = ?
         ORDER BY id_pedidos DESC
         LIMIT 20"
    );
    $consultaHistorico->execute([$_SESSION['id']]);
    $pedidosAnteriores = $consultaHistorico->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pedidosAnteriores as &$pedidoHistorico) {
        $consultaProdutosAntigos = $pdo->prepare(
            "SELECT p.nome, p.disponivel, ip.quantidade,
                    ip.preco_unitario, ip.subtotal
             FROM itens_pedido ip
             LEFT JOIN produto p
                ON p.id_produto = ip.id_produto
             WHERE ip.id_pedidos = ?"
        );
        $consultaProdutosAntigos->execute([
            $pedidoHistorico['id_pedidos']
        ]);
        $pedidoHistorico['itens'] =
            $consultaProdutosAntigos->fetchAll(PDO::FETCH_ASSOC);

        // Exibe também os pedidos antigos de um único produto.
        if (
            empty($pedidoHistorico['itens']) &&
            !empty($pedidoHistorico['id_produto'])
        ) {
            $consultaProdutoAntigo = $pdo->prepare(
                "SELECT nome, preco, disponivel
                 FROM produto
                 WHERE id_produto = ?"
            );
            $consultaProdutoAntigo->execute([
                $pedidoHistorico['id_produto']
            ]);
            $produtoAntigo = $consultaProdutoAntigo->fetch(PDO::FETCH_ASSOC);

            if ($produtoAntigo) {
                $quantidadeAntiga = max(
                    1,
                    (int)$pedidoHistorico['quantidade_produto']
                );

                $pedidoHistorico['itens'][] = [
                    'nome' => $produtoAntigo['nome'],
                    'quantidade' => $quantidadeAntiga,
                    'disponivel' => $produtoAntigo['disponivel'],
                    'preco_unitario' => $produtoAntigo['preco'],
                    'subtotal' => (float)$produtoAntigo['preco'] * $quantidadeAntiga
                ];
            }
        }
    }

    unset($pedidoHistorico);
}

include "./classes/cabecalho.php";
include "./classes/NavBar.php";
?>

<style>
:root {
    --rosa: #f7e1e7;
    --rosa-claro: #fbeef1;
    --marrom: #76545a;
    --escuro: #62434a;
    --branco: #fffdfc;
    --borda: #ead3d8;
}

body {
    margin: 0;
    background: var(--rosa);
    color: var(--marrom);
    font-family: Georgia, 'Times New Roman', serif;
}

.pagina {
    min-height: 70vh;
    padding: 35px 16px 55px;
    background: var(--rosa);
}

.container {
    width: min(94%, 900px);
    margin: auto;
}

.topo {
    text-align: center;
    margin-bottom: 28px;
}

h1 {
    font-size: clamp(28px, 4vw, 38px);
    font-weight: normal;
    color: var(--escuro);
    margin: 0 0 8px;
}

.sub {
    color: #98777d;
    margin: 0;
}

h2 {
    font-size: 22px;
    font-weight: normal;
    color: var(--escuro);
    margin: 25px 0 14px;
}

.lista {
    display: grid;
    gap: 13px;
}

/* Carrossel de produtos mais vendidos */
.carrossel-mais-vendidos {
    display: flex;
    gap: 16px;
    overflow-x: auto;
    padding: 4px 2px 16px;
    scroll-snap-type: x mandatory;
    scroll-behavior: smooth;
    -webkit-overflow-scrolling: touch;
}

.card-mais-vendido {
    flex: 0 0 220px;
    scroll-snap-align: start;
    overflow: hidden;
    background: var(--branco);
    border: 1px solid var(--borda);
    border-radius: 12px;
    padding: 12px;
    box-sizing: border-box;
}

.card-mais-vendido img,
.card-mais-vendido .sem-imagem {
    width: 100%;
    height: 145px;
    object-fit: cover;
    border-radius: 8px;
    background: var(--rosa-claro);
}

.card-mais-vendido h3 {
    margin: 11px 0 7px;
    color: var(--escuro);
    font-size: 18px;
    font-weight: normal;
}

.card-mais-vendido .preco {
    margin-bottom: 5px;
}

.card-mais-vendido .vendidos {
    margin: 5px 0 0;
    color: #98777d;
    font-size: 13px;
}

.card-mais-vendido button {
    width: 100%;
}

.carrossel-mais-vendidos::-webkit-scrollbar {
    height: 8px;
}

.carrossel-mais-vendidos::-webkit-scrollbar-thumb {
    background: #d9b9c1;
    border-radius: 10px;
}

.produto {
    display: flex;
    align-items: center;
    gap: 17px;
    background: var(--branco);
    border: 1px solid var(--borda);
    border-radius: 12px;
    padding: 12px;
}

.produto img,
.sem-imagem {
    width: 112px;
    height: 105px;
    object-fit: cover;
    border-radius: 8px;
    background: var(--rosa-claro);
    flex-shrink: 0;
}

.sem-imagem {
    display: grid;
    place-items: center;
    font-size: 13px;
    color: #98777d;
}

.info {
    flex: 1;
    min-width: 0;
}

.info h3 {
    margin: 0 0 8px;
    color: var(--escuro);
    font-size: 19px;
    font-weight: normal;
}

.preco {
    font-weight: bold;
    font-size: 18px;
    margin: 0;
}

.descricoes-receita {
    margin-top: 10px;
    padding-top: 9px;
    border-top: 1px solid var(--borda);
}

.descricao-receita {
    margin: 5px 0 0;
    font-size: 14px;
    line-height: 1.5;
    color: #896a70;
}

.descricao-receita strong {
    color: var(--escuro);
}

.form,
.aviso,
.carrinho {
    max-width: 700px;
    margin: 25px auto 0;
    padding: 25px;
    background: var(--branco);
    border: 1px solid var(--borda);
    border-radius: 12px;
    box-sizing: border-box;
}

label {
    display: block;
    margin: 13px 0 6px;
    color: var(--escuro);
}

select,
input[type="number"] {
    width: 100%;
    padding: 12px;
    border: 1px solid #dfcdd1;
    border-radius: 8px;
    background: #fff;
    color: var(--escuro);
    font: 15px Georgia, serif;
    box-sizing: border-box;
}

button {
    margin-top: 12px;
    padding: 11px 18px;
    border: 0;
    border-radius: 8px;
    background: var(--marrom);
    color: white;
    font: bold 14px Georgia, serif;
    cursor: pointer;
}

button:hover {
    background: var(--escuro);
}

.botao-remover {
    background: #a65c69;
}

.botao-atualizar {
    margin-bottom: 5px;
}

.item-carrinho {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 105px 115px auto;
    gap: 12px;
    align-items: center;
    padding: 15px 0;
    border-bottom: 1px solid var(--borda);
}

.item-carrinho strong {
    color: var(--escuro);
}

.item-carrinho p {
    margin: 5px 0 0;
}

.subtotal {
    text-align: right;
    font-weight: bold;
}

.total {
    text-align: right;
    font-size: 22px;
    color: var(--escuro);
    font-weight: bold;
    margin-top: 20px;
}

.aviso {
    text-align: center;
}

.erro {
    color: #9b3030;
}

.sucesso {
    color: #39734a;
}

.login-link {
    color: var(--escuro);
    font-weight: bold;
}

.orientacao-pagamento {
    line-height: 1.5;
    color: #896a70;
}

.aviso-pagamento {
    margin-top: 16px;
    padding: 14px 16px;
    background: var(--rosa-claro);
    border: 1px solid var(--borda);
    border-radius: 9px;
    line-height: 1.5;
}

.aviso-pagamento ul {
    margin: 8px 0;
    padding-left: 22px;
}

.aviso-pagamento small {
    display: block;
    color: #896a70;
}

.historico {
    max-width: 700px;
    margin: 25px auto;
    padding: 25px;
    background: var(--branco);
    border: 1px solid var(--borda);
    border-radius: 12px;
    box-sizing: border-box;
}

.pedido-antigo {
    padding: 17px 0;
    border-bottom: 1px solid var(--borda);
}

.pedido-antigo:last-child {
    border-bottom: none;
}

.pedido-antigo h3 {
    margin: 0 0 10px;
    color: var(--escuro);
    font-weight: normal;
}

.pedido-antigo p {
    margin: 6px 0;
    line-height: 1.5;
}

.pedido-antigo ul {
    padding-left: 22px;
    line-height: 1.7;
}

.botao-refazer {
    background: #98777d;
}

.status-pedido {
    color: #896a70;
    font-weight: bold;
}

.produto-indisponivel {
    color: #a65c69;
    font-size: 13px;
}

@media(max-width: 700px) {
    .item-carrinho {
        grid-template-columns: minmax(0, 1fr) 90px;
    }

    .subtotal {
        text-align: left;
    }

    .item-carrinho form {
        grid-column: 1 / -1;
    }
}

@media(max-width: 560px) {
    .produto {
        gap: 11px;
    }

    .produto img,
    .sem-imagem {
        width: 82px;
        height: 82px;
    }

    .info h3 {
        font-size: 16px;
    }

    .form,
    .carrinho {
        padding: 19px;
    }
}
</style>

<main class="pagina">
<div class="container">

    <header class="topo">
        <h1>Nosso Cardápio</h1>
        <p class="sub">Escolha seus produtos favoritos!</p>
    </header>

    <?php if ($erro !== ''): ?>
        <div class="aviso erro"><?= h($erro) ?></div>
    <?php endif; ?>

    <?php if ($mensagem !== ''): ?>
        <div class="aviso sucesso"><?= h($mensagem) ?></div>
    <?php endif; ?>

    <?php if (empty($produtos)): ?>

        <div class="aviso">
            No momento, não há produtos disponíveis. Volte mais tarde!
        </div>

    <?php else: ?>

        <?php if (!empty($produtosMaisVendidos)): ?>
            <section class="secao-mais-vendidos" aria-label="Produtos mais vendidos">
                <h2>Mais vendidos</h2>
                <p class="sub">Os queridinhos dos nossos clientes!</p>

                <div class="carrossel-mais-vendidos">
                    <?php foreach ($produtosMaisVendidos as $produtoDestaque): ?>
                        <article class="card-mais-vendido">
                            <?php if (!empty($produtoDestaque['imagem_url'])): ?>
                                <img
                                    src="<?= h($produtoDestaque['imagem_url']) ?>"
                                    alt="<?= h($produtoDestaque['nome']) ?>"
                                    loading="lazy"
                                >
                            <?php else: ?>
                                <div class="sem-imagem">Sem imagem</div>
                            <?php endif; ?>

                            <h3><?= h($produtoDestaque['nome']) ?></h3>
                            <p class="preco">
                                R$ <?= number_format(
                                    (float)$produtoDestaque['preco'],
                                    2,
                                    ',',
                                    '.'
                                ) ?>
                            </p>
                            <p class="vendidos">
                                <?= (int)$produtoDestaque['total_vendido'] ?> unidade(s) vendida(s)
                            </p>

                            <form method="post" action="cardapio.php">
                                <input type="hidden" name="token" value="<?= h($token) ?>">
                                <input
                                    type="hidden"
                                    name="id_produto"
                                    value="<?= (int)$produtoDestaque['id_produto'] ?>"
                                >
                                <button
                                    type="submit"
                                    name="adicionar_carrinho"
                                    value="1"
                                >
                                    Adicionar ao carrinho
                                </button>
                            </form>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <h2>Nossos produtos</h2>

        <section class="lista">
        <?php foreach ($produtos as $produto): ?>
            <?php $idProdutoAtual = (int)$produto['id_produto']; ?>

            <article class="produto">

                <?php if (!empty($produto['imagem_url'])): ?>
                    <img
                        src="<?= h($produto['imagem_url']) ?>"
                        alt="<?= h($produto['nome']) ?>"
                    >
                <?php else: ?>
                    <div class="sem-imagem">Sem imagem</div>
                <?php endif; ?>

                <div class="info">
                    <h3><?= h($produto['nome']) ?></h3>

                    <p class="preco">
                        R$ <?= number_format(
                            (float)$produto['preco'],
                            2,
                            ',',
                            '.'
                        ) ?>
                    </p>

                    <?php
                    $receitasDoProduto =
                        $receitasPorProduto[$idProdutoAtual] ?? [];
                    ?>

                    <?php if (!empty($receitasDoProduto)): ?>
                        <div class="descricoes-receita">
                            <?php foreach ($receitasDoProduto as $receita): ?>
                                <p class="descricao-receita">
                                    <?php if (!empty($receita['nome_receita'])): ?>
                                        <strong><?= h($receita['nome_receita']) ?>:</strong>
                                    <?php endif; ?>
                                    <?= nl2br(h($receita['descricao'])) ?>
                                </p>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <form method="post" action="cardapio.php">
                        <input type="hidden" name="token" value="<?= h($token) ?>">
                        <input
                            type="hidden"
                            name="id_produto"
                            value="<?= $idProdutoAtual ?>"
                        >
                        <button
                            type="submit"
                            name="adicionar_carrinho"
                            value="1"
                        >
                            Adicionar ao carrinho
                        </button>
                    </form>
                </div>
            </article>
        <?php endforeach; ?>
        </section>

        <section class="carrinho" id="carrinho">
            <h2 style="margin-top:0">Meu carrinho</h2>

            <?php if (empty($itensCarrinho)): ?>
                <p>Seu carrinho está vazio. Escolha seus produtos favoritos!</p>
            <?php else: ?>

                <form method="post" action="cardapio.php#carrinho">
                    <input type="hidden" name="token" value="<?= h($token) ?>">

                    <?php foreach ($itensCarrinho as $item): ?>
                        <?php $produtoCarrinho = $item['produto']; ?>
                        <div class="item-carrinho">
                            <div>
                                <strong><?= h($produtoCarrinho['nome']) ?></strong>
                                <p>
                                    R$ <?= number_format(
                                        (float)$produtoCarrinho['preco'],
                                        2,
                                        ',',
                                        '.'
                                    ) ?> cada
                                </p>
                            </div>

                            <div>
                                <label for="qtd-<?= (int)$produtoCarrinho['id_produto'] ?>">
                                    Quantidade
                                </label>
                                <input
                                    type="number"
                                    id="qtd-<?= (int)$produtoCarrinho['id_produto'] ?>"
                                    name="quantidades[<?= (int)$produtoCarrinho['id_produto'] ?>]"
                                    min="1"
                                    max="99"
                                    value="<?= (int)$item['quantidade'] ?>"
                                    required
                                >
                            </div>

                            <div class="subtotal">
                                R$ <?= number_format(
                                    $item['subtotal'],
                                    2,
                                    ',',
                                    '.'
                                ) ?>
                            </div>

                            <button
                                type="submit"
                                name="remover_produto"
                                value="<?= (int)$produtoCarrinho['id_produto'] ?>"
                                formaction="cardapio.php"
                                formmethod="post"
                                formnovalidate
                                onclick="this.form.insertAdjacentHTML('beforeend', '<input type=&quot;hidden&quot; name=&quot;id_produto&quot; value=&quot;<?= (int)$produtoCarrinho['id_produto'] ?>&quot;>');"
                                class="botao-remover"
                            >
                                Remover
                            </button>
                        </div>
                    <?php endforeach; ?>

                    <button
                        type="submit"
                        name="atualizar_carrinho"
                        value="1"
                        class="botao-atualizar"
                    >
                        Atualizar quantidades
                    </button>
                </form>

                <p class="total">
                    Total: R$ <?= number_format(
                        $totalCarrinho,
                        2,
                        ',',
                        '.'
                    ) ?>
                </p>

                <?php if (
                    !isset($_SESSION['tipo'], $_SESSION['id']) ||
                    $_SESSION['tipo'] !== 'cliente'
                ): ?>
                    <div class="aviso">
                        <p>Entre na sua conta para finalizar sua compra.</p>
                        <a class="login-link" href="login.php">
                            Entrar / Fazer cadastro
                        </a>
                    </div>
                <?php else: ?>
                    <form
                        class="form"
                        method="post"
                        action="cardapio.php"
                    >
                        <h2 style="margin-top:0">Finalizar compra</h2>

                        <p class="orientacao-pagamento">
                            Confira os produtos e escolha como deseja pagar.
                        </p>

                        <input
                            type="hidden"
                            name="token"
                            value="<?= h($token) ?>"
                        >

                        <label for="forma_pagamento">
                            Forma de pagamento:
                        </label>

                        <select
                            name="forma_pagamento"
                            id="forma_pagamento"
                            required
                        >
                            <option value="">Selecione como deseja pagar</option>
                            <option value="pix">Pix — após confirmação do pedido</option>
                            <option value="dinheiro_retirada">Dinheiro — na retirada</option>
                            <option value="debito_retirada">Cartão de débito — na retirada</option>
                            <option value="credito_retirada">Cartão de crédito — na retirada</option>
                        </select>

                        <div class="aviso-pagamento">
                            <strong>Como funciona o pagamento?</strong>
                            <ul>
                                <li>
                                    <strong>Pix:</strong>
                                    os dados para transferência serão informados
                                    após a confirmação do pedido pela doceria.
                                </li>
                                <li>
                                    <strong>Dinheiro ou cartão:</strong>
                                    o pagamento será feito presencialmente
                                    no momento da retirada.
                                </li>
                            </ul>
                            <small>
                                Este site registra o pedido e a forma de pagamento.
                                Ele ainda não processa pagamentos online.
                                Não informe dados de cartão neste formulário.
                            </small>
                        </div>

                        <button
                            type="submit"
                            name="finalizar_pedido"
                            value="1"
                        >
                            Confirmar pedido
                        </button>
                    </form>
                <?php endif; ?>

            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if (
        isset($_SESSION['tipo'], $_SESSION['id']) &&
        $_SESSION['tipo'] === 'cliente'
    ): ?>
        <section class="historico" id="historico">
            <h2 style="margin-top:0">Meus pedidos anteriores</h2>

            <?php if (empty($pedidosAnteriores)): ?>
                <p>Você ainda não realizou nenhum pedido.</p>
            <?php else: ?>
                <p class="sub">
                    Confira suas compras anteriores ou refaça um pedido.
                </p>

                <?php foreach ($pedidosAnteriores as $pedido): ?>
                    <article class="pedido-antigo">
                        <h3>
                            Pedido #<?= (int)$pedido['id_pedidos'] ?>
                        </h3>

                        <p>
                            <strong>Data:</strong>
                            <?= date(
                                'd/m/Y',
                                strtotime($pedido['data'])
                            ) ?>
                        </p>

                        <p class="status-pedido">
                            Status: <?= h($pedido['status']) ?>
                        </p>

                        <strong>Produtos:</strong>

                        <?php if (!empty($pedido['itens'])): ?>
                            <ul>
                                <?php foreach ($pedido['itens'] as $item): ?>
                                    <li>
                                        <?= h($item['nome'] ?? 'Produto não identificado') ?>
                                        — <?= (int)$item['quantidade'] ?> unidade(s)
                                        <?php if (isset($item['disponivel']) && (int)$item['disponivel'] === 0): ?>
                                            <strong class="produto-indisponivel"> — Produto não disponível</strong>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p>Não foi possível localizar os produtos desse pedido.</p>
                        <?php endif; ?>

                        <p>
                            <strong>Total:</strong>
                            R$ <?= number_format(
                                (float)$pedido['valor_total'],
                                2,
                                ',',
                                '.'
                            ) ?>
                        </p>

                        <?php if (!empty($pedido['itens'])): ?>
                            <form method="post" action="cardapio.php">
                                <input
                                    type="hidden"
                                    name="token"
                                    value="<?= h($token) ?>"
                                >
                                <input
                                    type="hidden"
                                    name="id_pedido"
                                    value="<?= (int)$pedido['id_pedidos'] ?>"
                                >
                                <button
                                    type="submit"
                                    name="refazer_pedido"
                                    value="1"
                                    class="botao-refazer"
                                >
                                    Refazer este pedido
                                </button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

</div>
</main>

<?php include "./classes/rodape.php"; ?>
