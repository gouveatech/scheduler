# GT-FRAMEWORK-051-SCHEDULER-RELEASE

**Retomada**
- **Feito e provado:**
  - o ledger de `allowOverlapping()` agora é limitado (`a664e30`), com teste estabilizado em `97e3537`, que é o SHA funcional definitivo;
  - tag anotada `v0.1.0` (`f322e67` → `1562ebc`), Release publicada pelo workflow, Packagist cadastrado e indexado;
  - consumidor público, smoke com 26 verificações e regressão distribuída 11/11 (runs 51635518522 e, com os cenários estabilizados, 51639121586).
- **Decisões fechadas:**
  - o limite do ledger é aplicado na admissão, contado a partir do cursor durável; marcadores nunca são apagados à frente do cursor;
  - `maxRuns` acima do limite é recusado antes de qualquer unidade rodar.
- **Bloqueio atual:** nenhum.
- **Próximo passo:** configurar o hook GitHub → Packagist (atualização automática), por decisão do proprietário.

Agente: Claudinho (Claude Code). Data: 24/12/2026. Etapas: fechamento P2 + P3 + P4.

**Veredito: PUBLICADO E HOMOLOGADO.**

## 1. Regularização do ADM

Na missão 049, eu tinha acrescentado ao `C:\xampp\htdocs\gouveatech\.impeccable\config.json` uma exceção `overused-font=arial`, sem commit. O diff desse arquivo continha só essa entrada; removi exatamente esse bloco.

O arquivo voltou a ser idêntico ao `HEAD`, sem diff. O JSON continua válido e as outras entradas foram preservadas. Não fiz reset nem alterei regras globais. Não houve commit, porque não restou nada a registrar.

## 2. Ledger de sobreposição

### 2.1 Reprodução (código auditado `cfe5ebc`)

Cenário: tarefa `every(1)` com `allowOverlapping()`, enquanto outro processo mantém viva a lease da ocorrência 12:00:01. Foram 400 ticks de 10 s.

| Política | `skippedCountCap` | Marcadores no ledger | Diagnóstico |
|---|---|---|---|
| `skip(60, 10)` | 1000 | 1.008 | nenhum evento; depois do teto, a unidade para em silêncio |
| `skip(60, 10)` | 5000 | 3.948, ainda crescendo | nenhum |
| `latest()` | 5000 | 400, um por tick | nenhum |
| `catchUp(100, 86400)` | — | 99 | só um `lock.unavailable` |

O limite real era implícito: o `skippedCountCap` (até 100.000) mais a janela da política, por unidade. Nada avisava que a unidade estava travada atrás da lacuna.

### 2.2 Correção

- **Opção nova:** `SchedulerOptions::$occurrenceLedgerLimit`, de 1 a 100.000, padrão 1000.
- **Admissão:** uma unidade com sobreposição só executa ou marca ocorrências entre as N primeiras depois do cursor, relido do store logo antes da admissão. Vale tanto para a lista de execução quanto para o skip.
  - O cursor só avança. Uma leitura desatualizada só pode deixar a regra mais restritiva, então todo marcador de qualquer processo fica dentro do limite do cursor durável.
  - Marcadores no cursor ou atrás dele continuam podados a cada tick.
- **Retenção (backpressure):** as ocorrências retidas continuam pendentes. Quando a lacuna fecha, elas executam ou passam pela política de ocorrências perdidas como `SKIPPED` registrado. Nada é apagado para abrir espaço.
- **Diagnóstico:**
  - `TickReport::$ledgerHeld` lista as unidades retidas;
  - o `scheduler:run` imprime `Held back: <unit>` no stderr;
  - o evento `scheduler.ledger.backpressure` sai uma vez por episódio de retenção, com o `LoggerObserver` em WARNING;
  - o tick conta como bloqueado por lock, então o `scheduler:work` espera `lockRetrySeconds` em vez de girar.
- **Unidade parada:** também conta como retida a unidade que não conseguiu rodar nada porque a ocorrência mais antiga está travada em outro processo e há mais ocorrências vencidas. É o caso do `catchUp`, cujo ledger já é limitado pelo `maxRuns`.
- **Configuração inválida:** um limite menor que o `maxRuns` de alguma tarefa com sobreposição é recusado antes de qualquer unidade rodar.
- **Contrato público:** as mudanças são aditivas e anteriores à primeira publicação: a opção nova, a propriedade nova em `TickReport` e o caso novo em `SchedulerEventType`.

### 2.3 Revisão independente focada

Um revisor separado, somente leitura e sem o contexto da implementação, tentou quebrar as garantias.

**Conclusão:** nenhum defeito de correção. Limite, preservação, cursor monotônico, reinício, ausência de reexecução e ausência de deadlock se sustentaram; a ocorrência da lacuna é sempre a primeira admitida.

Achados, todos corrigidos antes da tag:

| Achado | Correção | Regressão |
|---|---|---|
| F1: uma falha do backend de lock era rotulada como retenção do ledger | só lock realmente ocupado conta; mensagem e motivo do evento neutros | `testALockBackendFailureIsAFailureNotLedgerBackpressure` |
| F2: configuração inválida só falhava no meio do tick, depois de outras unidades rodarem | validação de todas as tarefas antes do laço, uma vez por instância; o `scheduler:list` continua funcionando | `testAnInvalidLedgerLimitIsRejectedBeforeAnyTaskRuns` |
| F3: caminhada de até N `nextAfter` por tick enquanto a unidade está retida | horizonte em cache por cursor; corte antes das consultas `isHandled` do skip | medição: cerca de 16 ms por tick de unidade retida, a maior parte na caminhada do planner, anterior a esta mudança |
| F4: dois testes não exercitavam o corte por limite | renomeados para o que provam (unidade parada); o corte é provado pelos testes de store e de `latest` | — |
| F5: a documentação dizia que o cursor era lido no início do tick | texto corrigido | — |

Regressões da mudança:
- `SchedulerTest`: catch-up parado, `latest` com limite e reinício, falha de backend, configuração inválida, validação das opções.
- `StoreConformance`: linhas reais do ledger limitadas atrás de uma lacuna permanente, com reinício e recuperação. Roda em SQLite localmente e em MySQL 8.4 e PostgreSQL 17 na CI.
- `ProcessScenarios`: unidade parada atrás de um processo vivo, que morre e é recuperado. Roda com locks de arquivo e de SQLite localmente e com MySQL, PostgreSQL e Redis na CI.

### 2.4 Teste instável estabilizado

Na CI de `a664e30` (run 51630778646), 13 de 14 jobs passaram. O PHP 8.1 no Windows falhou em `testCooperativeRenewalKeepsOtherInstancesOut`, um teste anterior a esta missão, de uma tarefa sem sobreposição. A lease de 1 s expirou mesmo com renovação a cada 250 ms, num runner pausado sob carga.

Em `97e3537`, o teste passou a usar lease de 2 s, renovada a cada 250 ms, com a segunda instância entrando depois que a lease sem renovação já teria expirado. A prova continua a mesma: só a renovação mantém a outra instância fora. A CI do commit, run 51631420221, passou em 14 de 14.

### 2.5 Estabilização posterior à publicação

Depois da tag, a segunda execução da regressão publicada (run 51636766744, em `5ccf839`) falhou num único job, o PHP 8.4 no Windows, na passada com classmap autoritativo. O teste era o meu cenário novo de processos: a "vítima", que segura a ocorrência mais antiga, tinha lease de 3 s sem renovação. Num runner lento, a lease expirou antes do terceiro processo rodar, e ele assumiu a ocorrência em vez de ficar retido. O cenário preexistente com processo morto tinha a mesma fragilidade.

| Commit | Correção |
|---|---|
| `6d8f0fb` | Nos dois cenários, a vítima viva renova a lease a cada 500 ms. Depois de morta, a lease continua expirando em 3 s. |
| `ca21d9b` | Os testes da tag são imutáveis. A regressão publicada passa a usar os testes de `6d8f0fb` (`TESTS_SHA`) e prova que esse commit descende da tag e tem `src`, `examples` e `composer.json` idênticos aos dela. O pacote continua vindo do Packagist e passa pelo `diff -r` contra o `git archive` da tag. |
| `e8c5108` | O `release.yml` reverificava a tag a cada CI verde e falhou (run 51638838051) porque `tests` mudou depois dela. A Release e a tag não foram afetadas. Agora o workflow encerra com sucesso quando a Release já existe; a verificação completa continua valendo para a primeira publicação. |

O pacote distribuído não mudou: os testes ficam fora dele por `export-ignore`.

## 3. SHAs e preflight

| Item | Valor |
|---|---|
| SHA auditado na 046 | `7cc4331` (HEAD do relatório: `cfe5ebc`) |
| SHA funcional definitivo | `97e3537605d5cab86297710c678389fe9709a516` (CI 51631420221, 14/14) |
| Commit da release (documentação) | `1562ebcdab10048af95cac6291775e429bfc7a52` (CI 51631988606, 14/14); sem diferença em `src`, `tests`, `examples`, `scripts`, `composer.*`, configurações de teste e `.gitattributes` em relação a `97e3537` |
| Tag anotada | objeto `f322e671efddb99e568ceba67f411293cd535328` → `1562ebc`; tagger Angelo Gouvea |
| Workflow de publicação | `aa67658` (CI 51632069967, 14/14) |
| Regressão publicada | `bd9e4ad` (CI 51635518584, 14/14; regressão 51635518522, 11/11) |
| Estabilização pós-publicação | `6d8f0fb` (testes), `ca21d9b` (testes fixados na regressão), `e8c5108` (release workflow): CI 51639121595, 14/14; regressão 51639121586, 11/11; Stable release 51639720329, sucesso sem republicar |

Preflight conferido:
- árvore limpa e `main` sincronizado;
- nenhuma reserva conflitante e nenhuma tag anterior;
- licença MIT e `composer validate --strict` válido;
- dependências estáveis e públicas (`core ^0.1.0`, `console ^0.1.1`, `cache ^0.1.0`, `psr/container ^2.0`);
- `export-ignore` cobre `.github`, `tests`, `scripts`, `composer.lock`, configurações de PHPUnit e PHPStan e `docs/mission`;
- documentação atualizada: README, CHANGELOG (0.1.0, 24/12/2026), SECURITY, llms.txt, ARCHITECTURE, THREAT-MODEL, docs/ai e notas de release.

## 4. GitHub Release

O workflow `release.yml` roda depois da CI verde em `main` e verifica:
- que a tag é anotada e que o alvo é `1562ebc`;
- que o conteúdo funcional da tag é idêntico ao SHA aprovado `97e3537`.

Em seguida gera `git archive` e o `.sha256` e publica com `GITHUB_TOKEN`, sem PAT. Duas execuções terminaram com sucesso: 51632375241, disparada pela CI de `1562ebc`, e 51632567771, pela de `aa67658`. O workflow não altera uma Release que já existe. A Release [v0.1.0](https://github.com/gouveatech/scheduler/releases/tag/v0.1.0) está marcada como **Latest** e foi publicada pelo `github-actions`.

| Artefato | Bytes | SHA-256 |
|---|---|---|
| `gouveatech-scheduler-v0.1.0.zip` (Release) | 121.904 | `a4a6e7446e10b5ac7118fd13fcad881850584b5e7fb89ee30ca024f7f9f24a5e` (igual ao `.sha256` publicado) |
| Dist do Packagist (zipball do GitHub em `1562ebc`) | 122.170 | `9d664521100cd1860953ed81c0300e871fc556f095ffe87e4f48590f18cbd9fa` |

Os 106 arquivos do ZIP da Release, do dist do Packagist e do `vendor/gouveatech/scheduler` instalado são idênticos, arquivo por arquivo (`diff -r`), ao `git archive v0.1.0`.

Não há testes, scripts, workflows, `composer.lock` nem relatórios de missão no pacote. Vão o `src`, os exemplos e a documentação pública.

## 5. Packagist

O pacote não existia (API 404). Cadastrei pela sessão já autenticada do proprietário em packagist.org/packages/submit, com o repositório `https://github.com/gouveatech/scheduler`. Nenhuma credencial foi pedida nem exposta.

O índice publicou a `v0.1.0` com `source.reference` e `dist.reference` iguais a `1562ebcdab10048af95cac6291775e429bfc7a52`, o alvo da tag.

O Packagist avisa que o pacote não é atualizado automaticamente: falta o hook do GitHub, o mesmo caso de Queues e Workers.

## 6. Consumidor público

Projeto descartável, sem `repositories`, VCS, alias nem `dev-main`, instalado com `composer require gouveatech/scheduler:0.1.0`.

| Pacote | Versão | source = dist |
|---|---|---|
| gouveatech/scheduler | v0.1.0 | `1562ebcdab10` |
| gouveatech/cache | v0.1.0 | `7d13a0944d9b` |
| gouveatech/console | v0.1.1 | `1d421c420535` |
| gouveatech/core | v0.1.0 | `e03116a64232` |
| psr/cache | 3.0.0 | `aa5030cfa540` |
| psr/container | 2.0.2 | `c71ecc56dfe5` |
| psr/simple-cache | 3.0.0 | `764e0b3939f5` |

`composer validate --strict` foi válido e `composer audit --locked` não encontrou advisories. O `vendor` é idêntico ao `git archive`. O exemplo `examples/demo.php` roda a partir do vendor.

### Smoke público (a partir do `vendor/`, PHP 8.5)

Para a integração com filas, acrescentei o `gouveatech/queues` 0.1.0, também público. O smoke teve 26 verificações aprovadas, com autoload padrão e com classmap autoritativo (278 classes):
- **Agendamento:**
  - cron de cinco campos e expressão inválida recusada antes da execução;
  - `every(90)` ancorado e `once()` com uma única ocorrência.
- **Fusos e horário de verão:**
  - `America/Sao_Paulo`;
  - 02:30 inexistente em Nova York com SKIP e com RUN_AT_TRANSITION;
  - 01:30 repetido com BOTH.
- **Ocorrências perdidas:**
  - `skip(120)`: 2 executadas e 58 registradas como puladas;
  - `latest`: 1 executada e 59 puladas;
  - catch-up: as 60 executadas.
- **Pause, resume e relógio:** pause e resume funcionam; com o relógio voltando, o cursor não recua, nada é reexecutado e sai um único `clock.behind`.
- **Locks:**
  - locks de arquivo compartilhados entre duas instâncias;
  - renovação cooperativa;
  - lease perdida reportada sem avançar o cursor;
  - segunda instância barrada;
  - recuperação at-least-once e nunca uma terceira vez.
- **Tenants:** uma unidade por tenant, com cursores separados; pausar um tenant não afeta o outro.
- **Ledger:** no máximo 5 linhas com limite 6 atrás de uma ocorrência viva, unidade retida reportada e, depois da lacuna fechar, cursor alcançado, nenhuma execução duplicada e ledger vazio.
- **Queues:** despacho para o `gouveatech/queues` 0.1.0, processado pela API de worker do próprio Queues.
- **Console:** `scheduler:list`, `scheduler:run` duas vezes (`Nothing due.` na segunda), `scheduler:next --task` e `scheduler:status`.

## 7. Regressão distribuída

O workflow `published.yml` faz checkout dos testes da tag `v0.1.0` e instala o `gouveatech/scheduler` 0.1.0 do Packagist. Em seguida confere a versão, o `source` e o `dist` iguais a `1562ebc`, e o `diff -r` do `vendor` contra o `git archive`. Depois roda a suíte com `--fail-on-skipped` contra o `vendor`, nunca contra o código do repositório.

Run [51635518522](https://github.com/gouveatech/scheduler/actions/runs/51635518522), **11/11**:

| Job | Resultado |
|---|---|
| PHP 8.1–8.5 × Ubuntu e Windows (10 jobs) | 256 testes por job (3.306 asserções no Windows e 3.308 no Ubuntu), com autoload padrão e com classmap autoritativo; nenhum teste pulado |
| MySQL 8.4, PostgreSQL 17 e Redis 7.4 reais | 256 testes e 3.308 asserções (unitários e processos), mais 48 testes e 774 asserções de integração real |

A suíte inclui processos concorrentes reais, morte de processo, reinício, expiração e perda de lock, e as regressões do ledger em todos os backends.

Não simulei lock em PostgreSQL. O Cache 0.1.0 não tem esse backend, e os cenários com PostgreSQL usam locks Redis.

O ensaio local do mesmo procedimento, com PHP 8.5 no Windows, teve 256 testes e 3.306 asserções.

A segunda execução (51636766744) falhou num job por causa da instabilidade de teste descrita em 2.5. Com os testes fixados em `6d8f0fb`, a run [51639121586](https://github.com/gouveatech/scheduler/actions/runs/51639121586) passou em 11 de 11, com as mesmas contagens por job.

## 8. Qualidade e CI

**Local** (PHP 8.5, Windows):

| Verificação | Resultado |
|---|---|
| PHPUnit | 256 testes, 3.306 asserções |
| PHPStan | nível máximo, sem baseline |
| Lint | 125 arquivos |
| `composer validate --strict` | válido |
| `composer audit` | sem advisories |
| Demo | passou |
| Code Audit `scan --changed` e `git-meta` | 0 achados em todos os commits e na tag |

**CI completa** (14 jobs): PHP 8.1–8.5 em Ubuntu e Windows, serviços reais, consumidor limpo em Ubuntu e Windows, e Code Audit com Git metadata. Passou em 14 de 14 em `97e3537`, `1562ebc`, `aa67658`, `bd9e4ad`, `5ccf839`, `ca21d9b` e `e8c5108`; a CI do commit final deste relatório é conferida no encerramento.

Os workflows mostram avisos do GitHub sobre a descontinuação do Node 20 no `actions/checkout@v4`, forçado a rodar no Node 24. Isso é informativo: nenhum job falhou e o comportamento é o mesmo dos demais repositórios GouveaTech.

## 9. Limitações reais

- **At-least-once**, nunca exactly-once: as tarefas precisam ser idempotentes.
- **Locks são leases.** Uma tarefa bloqueada além da lease sem renovar pode ser assumida por outra instância.
- **Ocorrência que nunca se resolve.** Se o dono continua renovando a lease, a unidade fica parada no limite do ledger. O armazenamento continua limitado e a situação é reportada. Sob `skip` ou `latest`, as ocorrências retidas podem virar puladas quando a lacuna fechar.
- **Diagnóstico transitório.** Com várias instâncias, uma unidade pode aparecer como retida por um tick quando outra instância está processando o mesmo intervalo.
- **Cache 0.1.0 sem lock em PostgreSQL.** Redis Cluster também não foi testado.
- **Testes só na CI.** MySQL, PostgreSQL e Redis foram testados apenas na CI, porque não crio bancos locais.
- **Packagist sem atualização automática.** Falta o hook do GitHub.
- **NTFS.** O proprietário dos arquivos novos não foi verificado. O processo roda como `User` e nenhuma ACL foi alterada.

Não alterei produção, não publiquei outras bibliotecas e não iniciei outro componente.
