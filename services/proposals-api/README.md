# proposals-api

API em Laravel 12 do [credit-messaging](../../README.md): cria e aprova propostas, grava os eventos na outbox, publica no broker e roda os consumers de contrato, assinatura e e-mail. Também recebe os webhooks do parceiro de assinatura e do burnbox.

Como rodar, testar e por onde estudar o código está no [README da raiz](../../README.md). As decisões estão em [docs/adr](../../docs/adr).
