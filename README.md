# Mini Passageiros

## Visão geral

Plataforma educacional web composta por dois aplicativos que compartilham o mesmo código de domínio:

1. **Painel web** — interface para professores, equipe pedagógica e administração, com páginas de cursos, disciplinas, atividades, notificações, CRM e configurações.
2. **API REST** — serviço interno consumido pelo painel e por clientes da API, com autenticação por JWT, controle de acesso por perfil e endpoints versionados.

O sistema foi construído em PHP com o microframework Slim, templates Twig e banco de dados MySQL/MariaDB.

## Principais funcionalidades

- Autenticação de utilizadores com sessão no painel e tokens JWT na API.
- Gestão de professores, turmas, disciplinas, cursos e anos letivos.
- Criação e organização de atividades e exercícios, incluindo questões de múltipla escolha, imagens, anexos e tempo limite.
- Registo de respostas e acompanhamento de progresso do aluno.
- Perfis de criança/tutor e preferências por perfil.
- Notificações internas e envio de e-mails transacionais por SMTP.
- CRM de atividades com acesso protegido por senha interna.
- Pesquisa, ajuda, suporte, regras de segurança e painel de matemática.
- Upload e gestão de ficheiros de apoio às atividades.
- Endpoints públicos e privados documentados internamente.

## Stack tecnológico

| Camada | Tecnologia |
|---|---|
| Linguagem | PHP 8.1 ou superior |
| Framework HTTP | Slim 4 |
| Templates | Twig |
| Base de dados | MySQL ou MariaDB com PDO |
| Configuração | vlucas/phpdotenv e variáveis de ambiente |
| Frontend | HTML, CSS e JavaScript servidos pelo próprio projeto |
| Autenticação | Sessão PHP no painel e JWT na API |

## Arquitetura

O projeto tem dois pontos de entrada HTTP:

- `index.php` na raiz: inicializa o painel web, carrega o Twig, os serviços e as rotas do painel.
- `api/index.php`: inicializa a API Slim, com tratamento de erros, CORS e rotas versionadas.

Ambos compartilham a pasta `src/` (configuração, controllers, serviços, middleware e helpers) e o código da API fica em `api/src/`. As rotas ficam em `routes.php` e `api/index.php`, respectivamente. A configuração é resolvida por ambiente: o arquivo `.env` fica apenas no servidor e nunca é versionado.

## Estrutura de diretórios

```text
api/            API REST e serviços do lado da API
assets/         Imagens, CSS e JavaScript do painel
controllers/    Controllers do painel web
docs/           (não incluído nesta publicação)
public/         Document root sugerido para o painel
scripts/        Utilitários de linha de comando
src/            Configuração, controllers, middleware, serviços e helpers
storage/        Diretórios de runtime (logs e uploads)
templates/      Templates Twig do painel
tests/          Testes automatizados, quando existirem
bootstrap.php   Inicialização do painel
index.php       Ponto de entrada do painel
routes.php      Definição das rotas do painel
composer.json   Dependências PHP
```

## Requisitos

- PHP 8.1 ou superior com as extensões PDO/MySQL, mbstring, openssl, json e fileinfo.
- Composer instalado.
- MySQL 5.7+ ou MariaDB compatível.
- Servidor web Apache com reescrita de URL habilitada (o projeto inclui regras de reescrita).

## Configuração

A configuração é feita por variáveis de ambiente carregadas de um arquivo `.env` na raiz do projeto. O arquivo não é versionado e deve ser criado no servidor. As variáveis reconhecidas são:

### Aplicação

- `APP_NAME`, `APP_ENV`, `APP_DEBUG`, `APP_TIMEZONE`, `APP_URL`, `APP_VERSION`.
- `API_BASE_URL`: endereço base usado internamente para compor chamadas à API.

### Banco de dados

- `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`.

### JWT e sessão

- `JWT_SECRET`, `JWT_ALGORITHM`, `JWT_EXPIRATION`, `JWT_REFRESH_BEFORE`, `JWT_MAX_SESSION_AGE`.

### CORS

- `CORS_ALLOWED_ORIGINS`, `CORS_ALLOWED_METHODS`, `CORS_ALLOWED_HEADERS`.

### CRM e upload

- `CRM_ATIVIDADES_SENHA`, `UPLOAD_MAX_SIZE`, `UPLOAD_ALLOWED_TYPES`, `UPLOAD_PATH`.

### E-mail e operação

- `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_SMTP_AUTH`, `MAIL_FROM`, `MAIL_FROM_NAME`, `MAIL_LOGO_URL`, `MAIL_ASSET_BASE_URL`.
- `SUPPORT_EMAIL`, `NOTIFICATION_EMAIL_MIN_INTERVAL_MINUTES`.

Em produção, o sistema exige as chaves críticas e interrompe a inicialização se alguma estiver ausente.

## Instalação

1. Executar a instalação das dependências PHP com o Composer.
2. Criar o arquivo `.env` no servidor com as variáveis acima.
3. Configurar o servidor web apontando para o document root adequado.
4. Ajustar permissões de escrita para os diretórios de runtime (`storage/`).
5. Ajustar o fuso horário e o ambiente (`APP_TIMEZONE` e `APP_ENV`).

## Execução local

O projeto pode ser servido pelo servidor embutido do PHP durante o desenvolvimento, apontando para o diretório público. Para a API, o ponto de entrada é o arquivo da pasta `api/`.

## Base de dados

Os scripts SQL e o schema do banco **não são publicados** neste repositório, por política de segurança. A estrutura do banco deve ser criada e mantida no ambiente de destino. O código espera as tabelas e colunas descritas no domínio do sistema.

## Segurança

- Nenhuma credencial, chave ou endereço de infraestrutura é versionado.
- Todas as configurações sensíveis são lidas do ambiente.
- O painel usa sessão protegida com cookies `HttpOnly` e `SameSite`; a API usa JWT.
- Uploads são limitados por tamanho e tipo.
- A documentação interna e os exemplos com dados de demonstração foram removidos desta publicação.

## Observações de manutenção

- O código foi preparado para respirar em dois ambientes distintos (desenvolvimento e produção) sem alteração de código, apenas com mudança de variáveis de ambiente.
- Logs e ficheiros enviados por utilizadores não fazem parte do repositório.
- As dependências de terceiros devem ser instaladas com o Composer a partir do arquivo de lock versionado.

## Licença

Código proprietário. Todos os direitos reservados ao titular do projeto. A publicação deste repositório não concede permissão de reutilização por terceiros.
