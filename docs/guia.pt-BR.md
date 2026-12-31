# Guia completo do plugin

[Español](guia.es.md) · [English](guide.en.md) · **Português**

Versão documentada: 0.1.3. Última atualização: 31 de dezembro de 2026.

## 1. Resumo

Este plugin cobra com cartão em lojas WooCommerce da Argentina por meio da [Payway](https://documentacion-ventasonline.payway.com.ar) (antiga Decidir). Foi pensado para trabalhar com o [Antifraude ClearSale para WooCommerce](https://github.com/Pablovildo/clearsale-woocommerce): entrega a ele todos os dados do cartão de que a análise de fraude precisa.

**Status:** pronto para validação por uma equipe técnica. **Ainda não deve ser usado em produção**, porque faltam os testes da [seção 10](#10-o-que-foi-testado-e-o-que-falta).

É um projeto independente, escrito do zero. Não é um produto oficial da Payway nem da ClearSale.

## 2. Como funciona

1. **O cliente preenche o cartão.** O número e o código de segurança vão direto do navegador para a Payway, que devolve um token de uso único.
2. **A loja cobra.** O servidor envia à Payway o token, o valor e as parcelas com a chave privada.
3. **A Payway responde.** O plugin salva o resultado, consulta os dados confirmados do cartão e só então marca o pedido como pago.
4. **A ClearSale recebe o pedido** com o cartão completo e os dados pessoais são apagados da loja.

### Uma ou duas etapas

A Payway configura cada loja em uma destas modalidades. O plugin a reconhece pela resposta: não é preciso escolher nada.

| Modalidade | Ao pagar | Com a ClearSale |
|---|---|---|
| Uma etapa | O valor é cobrado. O pedido passa a "Processando" | A análise ocorre depois da cobrança. Se for reprovado, a loja decide se devolve |
| Duas etapas | O pagamento é autorizado sem cobrar. O pedido fica "Aguardando" | A análise ocorre **antes** da cobrança. Se for aprovado, é cobrado; se for reprovado, é anulado |

**Recomendação:** peça à Payway a modalidade de duas etapas. Ela evita cobrar e devolver compras fraudulentas. A Payway dá 15 dias corridos para cobrar uma autorização. Visa Débito não aceita essa modalidade.

### Proteção contra cobranças duplicadas

- Cada tentativa leva uma referência única. Se a resposta da Payway se perde, o plugin procura o pagamento por essa referência em vez de cobrar de novo.
- Se não se sabe o que aconteceu, o pedido fica "Aguardando" e é consultado automaticamente durante cerca de 40 horas: após 2 minutos na primeira vez, e depois com esperas cada vez maiores. O cliente vê que seu pagamento está sendo confirmado.
- Se depois de três consultas a Payway não conhece o pagamento, o pedido passa a "Malsucedido" e o cliente pode tentar de novo.
- Um clique duplo não gera duas cobranças.
- Se o pedido for cancelado enquanto o pagamento está em dúvida e depois aparecer uma autorização, ela é anulada. Se aparecer uma cobrança, o pedido volta a "Processando" com uma nota de **ATENCIÓN** (atenção): prepare o pedido ou devolva o dinheiro.
- Se o cliente pagar ao mesmo tempo com outro meio, o pedido mantém esse outro pagamento. Uma autorização da Payway é anulada automaticamente; uma cobrança é avisada com uma nota de **ATENCIÓN** para devolvê-la no painel da Payway.
- Enquanto o pagamento não está confirmado, o pedido não é enviado à ClearSale. Uma aprovação da ClearSale não dá como pago um pedido sem pagamento.
- Se a tarefa agendada for interrompida ou o plugin tiver ficado desativado, uma revisão diária retoma as consultas, e também as cobranças e anulações pendentes.

## 3. Requisitos

- WordPress 6.5, WooCommerce 8.2 e PHP 7.4, ou versões posteriores.
- Loja em pesos argentinos (ARS) e HTTPS em produção.
- Chave pública e chave privada da Payway para cada ambiente. São fornecidas por soporte@payway.com.ar.
- WP-Cron em funcionamento, para confirmar pagamentos sem resposta e repetir cobranças ou anulações que falharam.
- Para a análise de fraude, Antifraude ClearSale para WooCommerce 0.7.2 ou posterior. Atualize os dois plugins juntos.

Funciona com a página de pagamento clássica, a de blocos e a página "Pagar pedido", e com HPOS.

## 4. Instalação

1. Envie o ZIP em **Plugins > Adicionar novo > Enviar plugin** e ative-o.
2. Abra **WooCommerce > Configurações > Pagamentos > Payway**.
3. Mantenha o ambiente de testes ativo e informe as chaves dele. Ao salvar, a conexão é verificada.
4. Preencha os planos dos cartões que você tem habilitados.
5. Ative o gateway e faça uma compra de teste.

Pode conviver com outro plugin da Payway: usa um identificador próprio, `pwfw`. Para não mostrar o mesmo meio duas vezes, ative apenas um.

Para gerar o ZIP a partir do repositório, execute `bin/build.sh`. O arquivo fica em `dist/`.

## 5. Configurações

A tela de configurações está em espanhol. A tradução está entre parênteses.

| Configuração | Uso |
|---|---|
| Activar (Ativar) | Mostra o gateway na loja |
| Título y Descripción (Título e Descrição) | Textos que o cliente vê |
| Ambiente | Testes ou produção. Um pagamento é sempre devolvido no ambiente em que foi cobrado |
| Claves (Chaves) | Públicas e privadas de cada ambiente. A privada nunca é mostrada depois de salva, nem na API do WooCommerce |
| Nombre en el resumen (Nome na fatura) | Até 25 caracteres, para a fatura do cartão |
| Tarjetas y cuotas (Cartões e parcelas) | Planos de cada cartão |
| ClearSale | Em duas etapas, cobra ao aprovar e anula ao reprovar. A tela avisa se falta configurar algo |
| Cybersource | Pede à Payway que não use a Cybersource. Só é necessário se os pagamentos forem recusados com `cybersource_error` |

As chaves também podem ser definidas no `wp-config.php`, o que é mais seguro:

```php
define( 'PWFW_PUBLIC_KEY_LIVE', '…' );
define( 'PWFW_PRIVATE_KEY_LIVE', '…' );
define( 'PWFW_PUBLIC_KEY_TEST', '…' );
define( 'PWFW_PRIVATE_KEY_TEST', '…' );
```

### Planos de parcelas

Cada plano é escrito como `parcelas=código:coeficiente`. O código e o coeficiente são opcionais.

| Texto | O que oferece |
|---|---|
| `1` | Um pagamento |
| `1, 3, 6` | 1, 3 e 6 parcelas sem acréscimo |
| `1, 6:1.15` | 1 pagamento, ou 6 parcelas com 15 % de acréscimo |
| `3=13` | 3 parcelas, informadas à Payway com o código de plano 13 |
| Vazio | O cartão não é oferecido |

- O acréscimo entra no pedido como "Costo de financiación" (custo de financiamento), sem impostos. Consulte seu contador sobre a necessidade de somá-los.
- Se o cliente mudar para outro meio de pagamento, o acréscimo é retirado do pedido.
- A Payway e a ClearSale recebem o mesmo total que o pedido mostra.
- Cartões de débito e pré-pagos só aceitam 1 parcela.
- A loja é responsável por informar o custo financeiro total exigido pela norma argentina. O plugin mostra a parcela e o total, não o CFT.

## 6. Uso com a ClearSale

1. Instale e configure o Antifraude ClearSale para WooCommerce.
2. Nas configurações dele, escolha **Payway (pwfw)** em "Medios de pago a analizar" (Meios de pagamento a analisar).
3. Se você opera em duas etapas, adicione **En espera** (Aguardando) em "Estados que inician el análisis" (Status que iniciam a análise).
4. Desative o modo passivo quando quiser que as decisões sejam aplicadas. No modo passivo, as autorizações são cobradas ou anuladas manualmente.

### Dados que a ClearSale recebe

| Dado | Campo da ClearSale | Origem |
|---|---|---|
| Primeiros 6 dígitos (BIN) | `CardBin` | Payway |
| Últimos 4 dígitos | `CardEndNumber` | Payway |
| Titular | `CardHolderName` | Payway |
| DNI do titular | `LegalDocument` | Payway |
| Validade | `CardExpirationDate` | Formulário |
| Bandeira | `CardType` | Cartão escolhido, validado pela Payway |
| Parcelas | `QtyInstallments` | Plano escolhido |
| Cupom | `Nsu` | Payway |
| ID do pagamento | `TRANSACTION_ID` | Payway |
| Valor com acréscimo | `Amount`, `TotalOrder` | Pedido |

"Payway" significa que o dado é consultado na Payway depois do pagamento: não se confia no que o navegador enviou. Se essa consulta falhar, usa-se o do formulário.

Se na ClearSale foi configurado um campo próprio para o documento do comprador, esse dado tem prioridade sobre o DNI do titular.

## 7. Operação diária

| Tarefa | Como fazer |
|---|---|
| Devolver tudo ou uma parte | Botão **Reembolso** do pedido |
| Cobrar uma autorização | Ação "Payway: cobrar la autorización", ou passar o pedido a "Processando" ou "Concluído" |
| Anular uma autorização | Ação "Payway: anular la autorización y cancelar", ou cancelar o pedido |
| Verificar um pagamento sem confirmação | Ação "Payway: consultar el pago" |

- Cobra-se o total atual do pedido. A Payway pode recusar um valor fora da faixa configurada para a loja.
- Se não for possível cobrar, o pedido volta a "Aguardando" e o motivo fica nas notas. Quando o status do pedido ou a decisão da ClearSale exigem a cobrança ou a anulação, elas são repetidas automaticamente durante cerca de 40 horas. Se também não der certo, uma nota de **ATENCIÓN** (atenção) pede para revisar no painel da Payway.
- Cancelar um pedido já cobrado **não** devolve o dinheiro: use **Reembolso**.
- Uma decisão da ClearSale não cobra um pedido que já foi cancelado, falhou ou foi reembolsado. Se alguém mudou o status antes, uma nota avisa que a autorização continua sem ser cobrada nem anulada.
- Se o pedido for cancelado enquanto a Payway cobra a autorização, a cobrança pode ser concluída. O pedido passa a "Processando" com uma nota de **ATENCIÓN** (atenção): prepare-o ou devolva o dinheiro.
- Se você reativar "cobrar ao aprovar" depois de desligá-lo, a revisão diária cobra as autorizações vigentes que a ClearSale aprovou nesse período.
- Se a Payway recusar uma devolução ou uma anulação, ela não é registrada como feita e o motivo fica visível. Ao cancelar um pedido autorizado, veja a nota: se a anulação falhou, a autorização continua ativa até que uma nova tentativa a anule. Você também pode usar a ação de anular ou o painel da Payway.
- Se a Payway não confirmar uma devolução, verifique o pagamento no painel dela antes de repeti-la. Ao repetir, o plugin compara o saldo com a Payway: se já estava feita, apenas a registra; se os valores não coincidem, não devolve nada.

## 8. Segurança e privacidade

- O número completo e o código de segurança nunca chegam à loja. Os campos não têm nome e o WooCommerce não pode enviá-los nem salvá-los.
- O token não é salvo.
- Titular, DNI e validade são salvos apenas se a ClearSale analisa o gateway. São apagados quando a ClearSale recebe o pedido, ou se o pagamento falha, é cancelado ou devolvido; se o pedido for abandonado, após sete dias. Também ao desinstalar.
- No pedido ficam BIN, últimos 4 dígitos, bandeira, parcelas, cupom e IDs, como histórico.
- Os registros (**WooCommerce > Status > Logs**, origem `payway`) não contêm dados pessoais, de cartão nem chaves.
- A API REST do WooCommerce e seus webhooks não incluem titular, DNI nem validade. Salvar as configurações pela API sem a chave privada mantém a que já existia.
- O formulário está na página da loja, portanto a loja continua tendo obrigações PCI DSS. Confirme com a Payway qual questionário se aplica.
- Mencione a Payway e a ClearSale na política de privacidade.

## 9. Problemas frequentes

| Sintoma | Causa provável |
|---|---|
| O gateway não aparece | Faltam chaves ou planos, a moeda não é ARS ou a produção não tem HTTPS |
| "No pudimos conectar con Payway" no formulário | Chave pública incorreta, sem conexão ou uma política de segurança de conteúdo (CSP) que bloqueia a Payway |
| "El número no corresponde a la tarjeta elegida" | O cliente escolheu crédito com um cartão de débito, ou o contrário |
| Recusa com `cybersource_error` | A loja tem a Cybersource ativa: use a configuração "Cybersource" ou peça à Payway que a desative |
| Pedido "Aguardando" sem cobrança | Loja em duas etapas, ou pagamento sem confirmação. Veja o bloco "Payway" do pedido |
| A ClearSale não recebe o pedido | Veja o aviso da configuração "ClearSale" |

Se você usa CSP, permita em `connect-src`: `https://ventasonline.payway.com.ar` e, para testes, `https://developers.decidir.com`.

## 10. O que foi testado e o que falta

| Teste | Resultado |
|---|---|
| Compra no ambiente de testes real da Payway, página clássica, uma etapa, 6 parcelas com acréscimo | Correta |
| Compra real de teste em "Pagar pedido" e em blocos, duas etapas | Correta |
| Cobrança e anulação de autorizações, devolução parcial e total na Payway | Corretas |
| Envio desses pedidos ao sandbox real da ClearSale | Aceitos com todos os dados da tabela anterior |
| Nenhum envio do navegador à loja contém o número nem o código | Verificado nas três páginas |
| Recusas, respostas perdidas, clique duplo e interrupções, com respostas simuladas | Corretos |
| WordPress 7.2 com WooCommerce 11.4 (com e sem HPOS) e WordPress 6.5 com WooCommerce 8.2 (este último com a versão 0.1.0) | Corretos, com PHP 8.3 |

Dois esclarecimentos sobre essas compras:

- A Payway bloqueia navegadores automatizados. No teste, a solicitação do token foi feita por um programa intermediário com os dados exatos do formulário. Falta repeti-la manualmente em um navegador comum.
- A decisão final da ClearSale foi simulada: o sandbox dela respondeu "recebido".

Falta, antes da produção:

- [ ] Compra manual com um navegador de computador e um de celular.
- [ ] Compra com as chaves de teste da própria loja.
- [ ] Recusa real de um cartão: o ambiente de testes da Payway aprova tudo.
- [ ] Decisão da ClearSale recebida por webhook.
- [ ] Primeira compra em produção de baixo valor, com sua devolução.
- [ ] Cada cartão e plano que será oferecido, incluídos os códigos de plano.
- [ ] PHP 7.4.

## 11. Limitações

- **3D Secure:** não está incluído. A documentação pública da Payway explica como iniciá-lo, mas a segunda etapa não está disponível com as chaves públicas de teste. Para adicioná-lo são necessárias chaves de uma loja com 3DS habilitado.
- **Cybersource:** os dados dela não são enviados. A análise é feita pela ClearSale. Podem ser adicionados com o filtro `pwfw_payment_request`.
- **Não inclui:** cartões salvos, assinaturas, pagamentos em dinheiro, link de pagamento, pagamentos divididos nem outras moedas.
- **Sem avisos da Payway:** a documentação dela não oferece um webhook. Uma devolução feita no painel da Payway não aparece no WooCommerce.
- **Dois cartões em uma compra:** não é aceito.

## 12. Contrato para outros plugins

Os dados são lidos do pedido com as funções do WooCommerce (`$order->get_meta()`), compatíveis com HPOS. Já estão salvos quando o pedido muda de status.

| Metadado | Conteúdo |
|---|---|
| `_pwfw_payment` | `id`, `state` (`captured`, `authorized` ou `voided`), `mode`, `reference`, `cents`, `refunded`, `returned`, `method_id`, `brand`, `bin`, `last4`, `installments`, `rate`, `ticket`, `authorization`, `time` |
| `_pwfw_card` | `holder`, `document`, `expiry` (MM/AAAA). Temporário |
| `_pwfw_pending` | Tentativa aberta. É apagada quando o pedido termina de mudar de status |

| Filtro | Uso |
|---|---|
| `pwfw_payment_request` | Completar o pagamento antes de enviá-lo à Payway |
| `pwfw_cards` | Alterar cartões e planos |
| `pwfw_keep_card_data` | Salvar titular, DNI e validade mesmo que a ClearSale não esteja ativa |

Com o plugin da ClearSale, usa os pontos de extensão dele: `csfw_payment_data`, `csfw_legal_document`, `csfw_order_submitted` e `csfw_status_received`.

## 13. Estrutura do código

| Arquivo | Função |
|---|---|
| `src/Gateway.php` | Gateway, configurações e validação do formulário |
| `src/Blocks.php` | Página de pagamento em blocos |
| `src/Payments.php` | Cobrar, confirmar, capturar, anular e devolver |
| `src/Api.php`, `src/ApiException.php` | Cliente da API da Payway |
| `src/Cards.php` | Meios de pagamento e planos |
| `src/CardData.php` | Dados temporários do titular |
| `src/ClearSale.php` | Integração com a ClearSale |
| `src/Messages.php` | Mensagens de recusa |
| `src/OrderAdmin.php` | Bloco e ações do pedido |
| `assets/` | Formulário do cartão |
| `tests/integration.php` | Testes automáticos |

```bash
WP_PATH=/caminho/para/um/wordpress/de/teste php tests/integration.php
```

Use um site descartável: o teste cria pedidos e altera as configurações.
