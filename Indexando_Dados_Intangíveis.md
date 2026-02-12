# Indexando dados intangíveis - otimizando consultas ao banco de dados usando colunas geradas

## Resumo

Este artigo aborda a otimização de consultas em bancos de dados relacionais, focando no problema de performance ao filtrar por cálculos de datas em tempo de execução (dados intangíveis). Utilizando a técnica de colunas geradas (Stored Generated Columns) em um experimento com 1 milhão de registros, demonstramos a vantagem de transformar esses cálculos em colunas físicas indexáveis, o que resulta em uma melhora no tempo de resposta de aproximadamente 4.5 vezes e uma redução de 45% na leitura de disco (I/O), por um pequeno custo de armazenamento adicional.  

## Introdução

Em sistemas de gerenciamento de banco de dados (SGBDs), é comum a necessidade de filtrar registros com base em cálculos realizados em tempo real, como por exemplo, o tempo decorrido desde a criação de um registro até o momento do seu processamento em uma requisição. Esses cálculos, embora essenciais para a lógica de negócios, são considerados "dados intangíveis" por não existirem como "colunas físicas" nas tabelas do banco de dados. Neste trabalho, o termo “dados intangíveis” é utilizado como uma abstração conceitual para valores derivados que não são persistidos fisicamente, o que dificulta sua indexação e compromete o desempenho das consultas. O problema surge quando tentamos indexar esses dados intangíveis, pois os otimizadores de consulta (Query Optimizers) geralmente não conseguem utilizar índices B-Tree quando funções matemáticas são aplicadas em cláusulas WHERE, resultando em consultas lentas que executam um Full Table Scan. Essas consultas podem se tornar um gargalo significativo, principalmente em tabelas de aplicações de grande escala, as quais podem conter milhões de registros gerados. Este artigo tem o objetivo de demonstrar como a utilização de colunas geradas (Stored Generated Columns) pode diminuir o tempo de resposta das consultas e reduzir a carga no servidor, transformando dados intangíveis em colunas físicas indexáveis, utilizando índices B-Tree, em troca de um leve custo de armazenamento adicional.

## Fundamentação Teórica

### Índices B-Tree
Índices B-Tree são estruturas de dados amplamente utilizadas em SGBDs para acelerar a recuperação de registros. A estrutura B-Tree armazena chaves ordenadas fisicamente. Como o resultado de uma função aplicada sobre uma coluna precisa ser avaliado linha a linha e não está persistido de forma ordenada no banco, o SGBD não consegue percorrer a estrutura para encontrar os valores, forçando a leitura sequencial da tabela. Por outro lado, quando os dados são armazenados em colunas físicas, o SGBD pode utilizar o índice para acessar diretamente os registros relevantes, o que resulta em uma melhoria significativa na performance, especialmente em tabelas com grande volume de dados. 

### SARGability
SARGability é um conceito que se refere à capacidade de uma consulta de utilizar índices. Uma consulta é considerada SARGable quando a cláusula WHERE pode ser resolvida usando um índice. No caso de funções aplicadas em colunas, a consulta não é SARGable, pois o SGBD não pode usar o índice para filtrar os registros, levando a uma degradação linear da performance a medida que o volume de dados aumenta. 

### Stored Generated Columns
Stored Generated Columns são colunas que armazenam o resultado de uma expressão ou função, e podem ser indexadas como qualquer outra coluna física. No MySQL, essas colunas são definidas usando a sintaxe `GENERATED ALWAYS AS (expression) STORED`, o que permite que o resultado do cálculo seja "materializado" e indexado, o que por sua vez, torna as consultas que usam essas colunas SARGable, melhorando significativamente sua performance. 

Embora este experimento utilize o MySQL, é importante ressaltar que o conceito de materialização de cálculos é um padrão arquitetural presente na maioria dos SGBDs modernos. O PostgreSQL implementa essa funcionalidade através de Generated Columns (ou Functional Indexes), o SQL Server via Persisted Computed Columns e o Oracle através de Virtual Columns. Portanto, a estratégia aqui demonstrada é agnóstica à tecnologia e aplicável a qualquer ambiente relacional.

## Metodologia

### Cenário
O experimento foi conduzido utilizando uma tabela populada com dados sintéticos, contendo 1 milhão de registros com datas de criação e resolução aleatórias, incluindo valores nulos para simular chamados em aberto. Isso representa um cenário típico para aplicações que precisam filtrar dados com base em cálculos de tempo decorrido. O ambiente de teste foi configurado utilizando o MySQL 8.0 rodando em um container Docker, garantindo isolamento de recursos e consistência nos resultados para ambos os cenários a serem testados, além de facilitar a replicação do experimento.

### Definição dos Testes
- **Cenário A (Controle)**: Neste cenário, a consulta utiliza o cálculo de tempo decorrido em tempo de execução, utilizando a função `TIMESTAMPDIFF` diretamente na expressão da cláusula WHERE, o que caracteriza um cenário de dados intangíveis, impedindo o uso de índices e forçando o SGBD a realizar um Full Table Scan.

- **Cenário B (Experimental)**: Neste cenário, a consulta utiliza uma coluna gerada (SGC) que armazena o resultado do cálculo de tempo decorrido. Sobre esta coluna, foi criado um índice B-Tree,permitindo que o SGBD realize a filtragem através de um Index Range Scan, resultando em um cenário de dados tangíveis.

Para validar a hipótese, foram comparadas duas abordagens distintas, mensurando-se o tempo médio de execução (após aquecimento de cache) e o custo computacional via EXPLAIN ANALYZE, que detalha o plano de execução da consulta, incluindo o tipo de acesso (Full Table Scan vs Index Range Scan) e a quantidade de dados consultados (I/O).

## Resultados e Discussão

### Análise do Cenário A

No Cenário A, a aplicação da função `TIMESTAMPDIFF` na coluna de data impediu o otimizador do MySQL de utilizar índices, tornando a consulta non-SARGable. Como resultado, o plano de execução (Figura 1) migrou para um Full Table Scan, obrigando o banco a ler sequencialmente cerca de 994.000 registros para aplicar o filtro em memória. Além da alta latência (~0.59s), essa abordagem gerou um custo alto de I/O, fazendo a movimentação de 368MB de dados internamente.

![Plano de execução do Cenário A mostrando Full Table Scan](explain_legacy1.1.png)
*Figura 1: Plano de execução detalhado indicando "Full Table Scan" e custo de leitura de 368MB.*

O EXPLAIN também revelou o uso de `Using temporary`, o que indica que o banco precisou alocar recursos adicionais (de buffer ou disco) para agrupar os dados calculados, já que o resultado da função não possui uma ordenação natural, o que é degradante para a performance, especialmente em tabelas de grande volume. Uma vez que o banco não pode utilizar índices, ele é forçado a ler toda a tabela, alocando na memória todos os registros para filtrar, o que acaba por custar ciclos de CPU e banda de memória para a execução do volume dos 368MB (que traduzindo para uma forma mais visível seria algo como 368.000.000 bytes / 1.000.000 linhas = approx 368 bytes por linha).

### Análise do Cenário B

No Cenário B, a materialização do cálculo com base em uma Coluna Gerada Armazenada permitiu a criação de um índice B-Tree (idx_faixa_resolucao). Isso alterou a natureza da consulta, permitindo que o otimizador utilizasse a estratégia de Index Range Scan (Figura 2). 

![Plano de execução do Cenário B mostrando Index Range Scan](explain_novo1.1.png)
*Figura 2: Plano de execução otimizado utilizando o índice na coluna gerada (Index Range Scan).*

A mudança amostrada foi drástica se comparada ao cenário anterior: o banco leu apenas as linhas pertinentes ao filtro (~497.000 registros), ignorando completamente os valores nulos e reduzindo a movimentação para 204MB (uma economia de 45% em I/O). O tempo médio de resposta caiu para aproximadamente 0.13s, representando um ganho na performance da consulta de aproximadamente 4.5 vezes. Ademais, como a árvore B-Tree mantém os dados fisicamente ordenados (alocando os dados em páginas ordenadas), a operação de agrupamento (GROUP BY) foi realizada instantaneamente, o que por sua vez eliminou a necessidade da utilização de uma tabela temporária (`Using temporary`), o que também contribuiu para a redução do custo computacional.

### Tabela: Comparativo de Performance

| Indicador de Performance | Cenário A (Controle) | Cenário B (Experimental) | Resultado |
| :--- | :--- | :--- | :--- |
| **Latência (Warm Cache)** | 0.59 segundos | **0.13 segundos** | 4.5x mais rápido |
| **Volume de Dados (I/O)** | 368 MB | **204 MB** | Redução de 45% dos dados movimentados |
| **Estratégia do Otimizador** | Full Table Scan (ALL) | **Index Range Scan** | Otimizado |
| **Custo Computacional** | Alto (Ordenação em memória) | **Baixo (Ordenado no Índice)** | Eficiente |

## Conclusão

Os resultados deste experimento validam que a dependência de dados intangíveis para a filtragem de registros em consultas impõe uma penalidade significativa à performance em bancos de dados relacionais. A utilização de funções de cálculo temporal (como TIMESTAMPDIFF) na cláusula WHERE impede a utilização de índices (tornando a consulta non-SARGable) e força o SGBD a realizar um Full Table Scan, resultando em uma alta movimentação de dados internos (I/O) e processamento de CPU para verificar os dados e descartar registros irrelevantes.

A implementação de Colunas Geradas Armazenadas demonstrou ser uma solução arquitetural eficaz para este cenário. Ao persistir o resultado do cálculo lógico na estrutura da tabela, foi possível converter uma operação de processamento linha a linha em uma operação de busca indexada (Index Range Scan).

As métricas coletadas, sendo uma redução de 45% na leitura de dados (I/O) e um ganho de performance de 4.5 vezes no tempo de resposta, confirmam a eficácia da nova implementação. Portanto, podemos concluir que, em sistemas que demandam filtragem baseada em dados calculados, o custo marginal de armazenamento adicional decorrente da materialização da coluna é um trade-off justificável. A otimização do design do esquema (movendo a complexidade da leitura para a escrita) provou-se superior à execução de cálculos em tempo real, garantindo uma melhor escalabilidade da aplicação frente ao crescimento do volume de dados.

## Referências

1. What Is Sargability in SQL? — Baeldung on SQL (artigo explicativo sobre SARGability):https://www.baeldung.com/sql/sargability

2. MySQL 8.0 Reference Manual — CREATE TABLE and Generated Columns: https://dev.mysql.com/doc/refman/8.0/en/create-table-generated-columns.html

3. MySQL 8.0 Reference Manual — Secondary Indexes and Generated Columns: https://dev.mysql.com/doc/refman/8.0/en/create-table-secondary-indexes.html

4. MySQL 8.4 Reference Manual — Optimizer Use of Generated Column Indexes: https://dev.mysql.com/doc/refman/8.4/en/generated-column-index-optimizations.html

5. MySQL 8.4 Reference Manual — WHERE Clause Optimization: https://dev.mysql.com/doc/refman/8.4/en/where-optimization.html

6. Github Repository with Experiment Code/Infos: https://github.com/SilvaJoaoP/IFTSI-TABD-LP
