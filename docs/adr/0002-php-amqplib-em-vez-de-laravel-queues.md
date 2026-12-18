# 0002 - Consumers com php-amqplib em vez de Laravel Queues

**Status:** aceita

## Contexto

O objetivo do projeto é aprender e demonstrar mensageria. O driver de filas do Laravel esconde exchange, binding, ack e dead-letter exchange atrás de uma abstração de jobs.

## Decisão

Os consumers do Laravel são comandos Artisan que usam `php-amqplib` diretamente, e a topologia (exchanges, filas, bindings, DLX) é declarada de forma explícita.

## Consequências

- Mais código do que usar `dispatch()` e `queue:work`, mas cada conceito fica visível e testável.
- Perdemos recursos prontos das Laravel Queues, como `failed_jobs` e o Horizon. O que precisarmos delas (retry, DLQ), implementamos nós mesmos.
- Para um produto com prazo, a escolha provavelmente seria a oposta. Aqui o aprendizado é o objetivo.
