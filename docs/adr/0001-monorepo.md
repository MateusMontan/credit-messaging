# 0001 - Monorepo

**Status:** aceita

## Contexto

O sistema tem uma API Laravel, um consumer NestJS, um mock de parceiro e a infraestrutura de apoio. Os serviços evoluem juntos, e o projeto precisa ser fácil de clonar e subir.

## Decisão

Um único repositório, com cada serviço em `services/` e a infraestrutura em `infra/`.

## Consequências

- Um `docker compose up` sobe o sistema inteiro.
- Mudanças que cruzam serviços (por exemplo, o formato de uma mensagem) entram num único commit.
- O CI precisa ser configurado por serviço, para não rodar tudo a cada mudança.
