# CLAUDE.md

このファイルは Claude Code (claude.ai/code) がこのリポジトリで作業する際のガイダンスを提供します。

## プロジェクト概要

EC-CUBE 4.2/4.3系管理画面向け EcAuth B2Bパスキー認証プラグイン（EcAuthLogin43）。
EcAuth Identity Provider と連携し、管理画面にパスキー（WebAuthn/FIDO2）認証を追加する。

## 注意事項

プラグインインストール後に docker 側で何らかの修正をしたり、 EC-CUBEコア側にパッチをあてるのは本来の EC-CUBE プラグインの開発要件から大きく逸脱するので絶対にしないでください。
EC-CUBEプラグインは、EC-CUBE管理画面の Webインストーラーからインストール可能なことが絶対条件です。
現在は開発用途で composer ローカルリポジトリを使用しています

## 開発コマンド

### Docker 環境

```bash
# 起動
docker compose up -d --build

# ログ確認
docker compose logs ec-cube

# 停止
docker compose down
```

### プラグインのインストール元（ローカルソース / package-api）

`docker-entrypoint.sh` は `ECCUBE_AUTHENTICATION_KEY` の有無でインストール元を切り替える。

| `ECCUBE_AUTHENTICATION_KEY` | インストール元 | コマンド | 用途 |
|---|---|---|---|
| 未設定（既定） | `/plugin`（ワーキングツリー） | `eccube:composer:require ec-cube/ecauthlogin43 --from=/plugin` | 日常の開発・PR CI |
| 設定済 | オーナーズストアの package-api | `eccube:composer:require ec-cube/ecauthlogin43 [version]` | 申請中パッケージの検証 |

`eccube:composer:require` は `--from` を付けると path リポジトリを追加し、**そのパッケージを
package-api リポジトリから exclude する**（`ComposerApiService::init()`）。したがって両立せず、
どちらか一方になる。

```bash
# 既定（ローカルソース）。compose が消費する秘密は無いので op run は不要
docker compose up -d --build

# 検証キーで package-api から「申請中のパッケージ」を入れる
op run --env-file=.env.verify.tpl -- docker compose up -d --build

# バージョンを固定する場合（非秘密なのでインラインで渡す）
# 値は検証したいバージョンに読み替える。省略すると最新が入る
ECAUTH_PLUGIN_VERSION=1.1.1 \
  op run --env-file=.env.verify.tpl -- docker compose up -d --build
```

`.env.tpl`（`CLIENT_ID` / `CLIENT_SECRET` / `WEB_APP_SUFFIX`）は compose ではなく
E2E の Playwright プロセスが読む値なので、compose の起動には要らない。staging の EcAuth を
設定に保存する E2E を回す場合だけ、後述の「E2E テスト」のとおり `ECAUTH_ALLOWED_HOSTS` を
合成して起動する。

検証キー（`X-ECCUBE-KEY`）はオーナーズストアにリリース申請すると発行される。
`ComposerApiService` は package-api へのリクエストに
`X-ECCUBE-KEY: {dtb_base_info.authentication_key}` を付けるため、entrypoint は
composer require の前にこの値を DB へ書き込む。管理画面「オーナーズストア > 認証キー設定」で
人が入力するのと同じ場所であり、EC-CUBE コアへのパッチではない。

**キーの扱い**: 値はコマンド引数に載せず、標準入力で渡した PHP スクリプトが `$_SERVER` から
読む。`ps` や docker のコマンドラインに現れないようにするため。ログにも出力しない。
（環境変数の参照に `getenv()` を使わないのは、スレッドセーフでなく Symfony でも非推奨のため。
`$_ENV` は `variables_order` に `E` が無いと空になるが、`$_SERVER` は `EGPCS` / `GPCS` の
どちらでも CLI SAPI が populate する。）

CI では `workflow_dispatch` の `install_source` を `package-api` にしたときだけ
1Password から読み込む（fork の PR には secrets が無いため、既定はローカルソース）。

### 静的解析

```bash
# PHPStan
composer phpstan

# Rector (dry-run)
composer rector

# PHP CS Fixer (dry-run)
composer cs-check
```

**重要**: 静的解析のために `composer install` を実行すると、リポジトリ直下に `vendor/` が生成される。
`docker-compose.override.yml` はリポジトリ直下を `/plugin` にマウントし、`docker-entrypoint.sh` の
`eccube:composer:require ec-cube/ecauthlogin43 --from=/plugin` がその `vendor/` ごとプラグインを取り込むため、
EC-CUBE 本体のオートローダーと衝突して起動に失敗する。

```
PHP Fatal error: Cannot declare class Composer\Autoload\ClassLoader, because the name is already in use
                 in /plugin/vendor/composer/ClassLoader.php
```

**Docker で動かす前に `rm -rf vendor` すること**（`vendor/` は `.gitignore` 済みで、生成物以外は失われない）。
CI では静的解析ジョブと E2E ジョブが別コンテナのため、この衝突は起きない。

同じ理由（リポジトリ直下がコンテナにマウントされている）で、`docker compose up` すると
プラグインインストーラが **`composer.json` を minify した 1 行 JSON に書き戻す**。追跡ファイルなので
`git status` に差分として現れる。コミットに混入させないよう `git checkout -- composer.json` で戻すこと。

### E2E テスト

```bash
pnpm install
pnpm exec playwright test
```

パスキー登録〜ログインの spec（`Tests/specs/passkey_auth.spec.ts`）は staging の EcAuth に
繋ぐため、`ECAUTH_BASE_URL` / `CLIENT_ID` / `CLIENT_SECRET` が要る（未設定ならスキップされる）。
CI と同じ 1Password の `ecauth-staging-app` から取得する。staging のホスト名は
`web_app_suffix` から合成するが、`op run --env-file` は変数展開より先にシークレット置換を
行うためテンプレート内では合成できない。`bash -c` のサブシェルで合成する。

```bash
# 1. staging の EcAuth を設定に保存できるよう、許可ホストを合成して起動する
op run --env-file=.env.tpl -- bash -c '
  ECAUTH_ALLOWED_HOSTS=".ec-auth.io,ecauth-staging-${WEB_APP_SUFFIX}.azurewebsites.net" \
  docker compose up -d --build'

# 2. E2E を実行する
op run --env-file=.env.tpl -- bash -c '
  ECAUTH_BASE_URL="https://ecauth-staging-${WEB_APP_SUFFIX}.azurewebsites.net" \
  BASE_URL=https://localhost:8081 \
  pnpm exec playwright test'
```

`ECAUTH_ALLOWED_HOSTS` に `.azurewebsites.net` のようなサフィックスを指定してはいけない
（EcAuthDocs #101）。「完全なホスト名」を足す。

## ディレクトリ構成

```
ec-cube4-ecauth/
├── composer.json                    # type: eccube-plugin, code: EcAuthLogin43
├── PluginManager.php                # 初期設定と、マイページの画面（dtb_page）の登録
├── EcAuthLoginEvent.php             # TemplateEvent サブスクライバ
├── EcAuthLoginNav.php               # 管理画面ナビゲーション
├── Controller/
│   ├── Admin/
│   │   ├── ConfigController.php     # プラグイン設定画面
│   │   └── PasskeyController.php    # パスキー管理画面
│   ├── Front/
│   │   ├── CustomerEntryPasskeyController.php # 会員登録の完了画面でのパスキーの作成
│   │   ├── CustomerPasskeyLoginController.php # 会員のパスキーログイン
│   │   ├── CustomerPasskeySetupController.php # パスワードでログインした直後の、パスキーの設定の案内
│   │   └── CustomerPasskeyController.php # マイページのパスキー管理
│   ├── EcAuthCallbackController.php # 認証コールバック（認証不要。管理者と会員で共通）
│   └── PasskeyAuthController.php    # パスキー認証/登録 API 中継
├── Command/
│   └── SyncCustomersCommand.php     # ecauth:customer:sync（未送信の会員の変更を送る）
├── EventListener/
│   ├── CustomerEntryListener.php    # パスワードを決めない会員登録と、メールアドレスの確認の記録
│   ├── CustomerChangeListener.php   # 会員の退会・削除・メール変更を記録する（onFlush）
│   └── CustomerSyncListener.php     # 応答の後に EcAuth へ送る（kernel.terminate）
├── Entity/
│   ├── CustomerSync.php             # plg_ecauth_login43_customer_sync（送信予定）
│   ├── Config.php                   # plg_ecauth_login43_config
│   ├── CustomerTrait.php            # dtb_customer に ecauth_subject / ecauth_verified_email_hash 追加
│   └── MemberTrait.php              # dtb_member に ecauth_subject 追加
├── Form/Type/
│   ├── Admin/ConfigType.php
│   └── Front/PasskeySignupType.php  # 会員登録画面の「パスワードを決めずに、パスキーで登録する」
├── Repository/
│   └── ConfigRepository.php
├── Security/
│   ├── AdminPasswordLoginListener.php # 管理画面のパスワード認証を拒否する
│   ├── CustomerPasskeyAuthenticator.php # 確認済みの会員を本体の仕組みでログインさせる
│   └── PasskeySetupPromptListener.php # パスワードでログインした会員を、パスキーの設定の案内へ進める
├── Service/
│   ├── AdminPasswordLoginPolicy.php # パスワード認証を無効化するかの判定
│   ├── B2BExternalId.php            # register/options に渡す external_id（member:{member_id}）
│   ├── CustomerLoginSession.php     # 会員のログインの途中経過（セッション）
│   ├── CustomerPasskeyService.php   # 会員のパスキーのビジネスロジック
│   ├── CustomerSyncPolicy.php       # 会員の変更を送るかどうかと、送り直す間隔
│   ├── CustomerSyncSender.php       # 会員の変更を EcAuth に送る
│   ├── EcAuthApiClient.php          # EcAuth API HTTP クライアント
│   ├── PasskeyAuthService.php       # 管理者のパスキー認証ビジネスロジック
│   ├── PasskeyCreationGrant.php     # 本人確認の後にだけ出す、パスキー作成の許可
│   ├── PasskeySetupPrompt.php       # パスキーの設定を勧めるかどうかの判定
│   └── UnusablePassword.php         # パスワードを決めない会員に入れる、誰も知らない値
├── Resource/
│   ├── config/services.yaml
│   ├── locale/messages.ja.yaml
│   ├── template/admin/
│   │   ├── config.twig
│   │   ├── passkey_list.twig
│   │   └── login_passkey.twig
│   ├── template/front/              # ログイン画面のボタン、マイページ、会員登録
│   └── assets/                      # @ecauth/auth-js のビルド済みファイル（コミットする。後述）
│       ├── js/ecauth-auth.umd.js
│       └── css/ecauth-auth.css
├── Tests/specs/                     # Playwright E2E テスト
├── Dockerfile
├── docker-compose.yml
├── docker-compose.override.yml
└── docker-entrypoint.sh
```

## EcAuth API エンドポイント（本プラグインが呼び出す）

| エンドポイント | 認証方式 | 用途 |
|----------------|----------|------|
| `POST /v1/b2b/passkey/authenticate/options` | client_id | チャレンジ取得 |
| `POST /v1/b2b/passkey/authenticate/verify` | client_id | 署名検証→認可コード |
| `POST /v1/b2b/passkey/register/options` | client_id + client_secret | 登録オプション |
| `POST /v1/b2b/passkey/register/verify` | client_id + client_secret | 登録完了 |
| `GET /v1/b2b/passkey/list` | Bearer Token | 一覧取得 |
| `DELETE /v1/b2b/passkey/{credentialId}` | Bearer Token | 削除 |
| `POST /v1/token` | client_id + client_secret | トークン交換 |

## コーディング規約

- **Entity プロパティ名は snake_case** を使用する（EC-CUBE 本体の規約に準拠）。PSR-12 の camelCase 推奨よりも EC-CUBE 本体との一貫性を優先する
- EC-CUBE 本体のコーディングスタイルに従う
- **関数定義（パラメータ）の末尾カンマは禁止**。PHP 8.0+ の構文であり、PHP 7.4 で動作しなくなるため。配列リテラルと関数呼び出しの末尾カンマ（PHP 7.3+ で可）はそのまま使ってよい
  - `Tests/.php-cs-fixer.dist.php` の `trailing_comma_in_multiline` から `parameters` を除外済み（`arrays` / `arguments` のみ対象）
  - `Tests/rector.php` の `phpVersion` は `PHP_74` に固定（7.4 互換のリファクタのみ適用）

## HTTP クライアント (PSR-18)

プラグイン内の HTTP 通信は **PSR-18 (`Psr\Http\Client\ClientInterface`)** の抽象に依存する。`GuzzleHttp\Client` を直接 `new` したり `use` したりしない。

- DI するインタフェース:
  - `Psr\Http\Client\ClientInterface` — HTTP 送信
  - `Psr\Http\Message\RequestFactoryInterface` — PSR-7 Request 生成
  - `Psr\Http\Message\StreamFactoryInterface` — PSR-7 Body 生成
- 実装バインドは `Resource/config/services.yaml` の以下 3 エントリで一元管理:
  ```yaml
  Psr\Http\Client\ClientInterface:
      class: GuzzleHttp\Client
      arguments:
          - { timeout: 30, http_errors: false }
  Psr\Http\Message\RequestFactoryInterface:
      class: GuzzleHttp\Psr7\HttpFactory
  Psr\Http\Message\StreamFactoryInterface:
      class: GuzzleHttp\Psr7\HttpFactory
  ```
- EC-CUBE 4.2+ は本体が `guzzlehttp/guzzle:^7` を依存として持つため Guzzle を利用。実装を差し替える場合は本エントリの class のみ変更する
- `composer.json` は `psr/http-client` / `psr/http-factory` / `psr/http-message` のみを require し、Guzzle は直接 require しない（本体経由で解決）
- 例外捕捉は `Psr\Http\Client\ClientExceptionInterface` を使う（Guzzle 固有の例外型には依存しない）

## 環境変数の取り扱い

**コード内で `getenv()` / `$_ENV` を直接参照しない**。Symfony の env プロセッサ (`%env(...)%`) を経由して DI で注入する。

- 環境変数名は `services.yaml` の `bind:` または個別サービスの `arguments:` で `%env(...)%` 展開してパラメータとしてサービスに渡す
- デフォルト値 (env 未設定時のフォールバック) は `parameters:` に定義し、`%env(default:<param名>:<ENV名>)%` で参照する
  ```yaml
  parameters:
      ecauth_default_discovery_url: 'https://api.ec-auth.io'

  services:
      Plugin\EcAuthLogin43\:
          # ...
          bind:
              $discoveryUrl: '%env(default:ecauth_default_discovery_url:ECAUTH_CLIENT_RESOLVE_URL)%'
  ```
- メリット:
  - モックテストで env を書き換えずにコンストラクタ引数で値を注入できる
  - `bin/console debug:container --env-vars` で env 使用箇所を一覧できる
  - env 未設定時のフォールバック値がコードではなく config に集約される

## EcAuth 連携で踏みやすい罠

### ecauth_subject は接続先テナント（client_id）を変えたらクリアが要る

`PasskeyAuthService::ensureB2BUser()` は `b2b_subject` を `dtb_member.ecauth_subject` に
永続化し、値があれば**無条件に再利用**する。一方 EcAuth 側の `B2BUser.Subject` は
Organization をまたいでグローバル一意なので、**テスト用テナントの `client_id` で試した後に
本番用へ差し替えると、別 Organization に同じ subject を登録しようとして必ず失敗する**
（`register/options` が 400、EcAuth 側ログに `Failed to create or retrieve B2BUser: <uuid>`）。

`reconcileEcauthSubjectFromOptions()` は救ってくれない。あれは `register/options` が 200 を
返した後の突き合わせなので、400 で弾かれるこのケースでは呼ばれる前に return する。

そのため `ConfigController::index()` が保存前後の `client_id` を比較し、変わっていれば
`PasskeyAuthService::clearAllEcauthSubjects()` で一括クリアする（#52）。テナントを移す以上、
旧 subject に紐づくパスキーはどのみち使えないため実害はない。設定画面は送信前に
`confirm()` を挟むが、**確認はあくまで UI 上の保険**で、クリアの判断はサーバー側の
新旧比較が行う（`curl` 等 JS を経由しない送信でも整合する）。

会員（`dtb_customer.ecauth_subject`）は管理者用の `client_id` では消さない。お客様用の Client に
属する値なので、**お客様用 Client ID が別のものに変わったとき**に `CustomerSubjectService::clearAll()`
が一括 UPDATE で消す。比較の相手は `front_client_id` ではなく `front_subject_client_id`
（紐付けを発行した Client ID）。一時的に空にして同じ ID で戻しても、会員のパスキーを失わないため。

判定条件（初回登録・同値・空白差ではクリアしない等）は EC-CUBE 非依存の
`Service/TenantChangePolicy` に切り出してある。`phpunit.xml.dist` は EC-CUBE のカーネルを
起動しないため、コントローラやサービスに直接書くとユニットテストで固定できない。

### 管理者用とお客様用の Client を取り違えない

管理者用（B2B）とお客様用（B2C）は同じテナントの別の Client で、Base URL は共通。

- API を呼ぶときの Client は `ClientPurpose` で指定する。認可コードの交換と ID トークンの検証は
  `TokenExchangeService::exchange()` が同じ用途で行うので、片方だけを自前で呼ばない
- 設定画面は、逆の欄への入力を**保存前に**エラーにする（保存すると管理者の紐付けが消えるため）。
  判定は `FrontClientPolicy`。組織コードが `-front` で終わるサイトの管理者用 Client ID は形だけでは
  お客様用と区別できないので、client-resolve の `tenant_name` で確かめる
- お客様用が管理者用と同じ接続先かは、client-resolve の結果どうしを比べる。staging のように
  解決できない環境では、警告を出して保存する

### コールバックの URL は管理者と会員で共通

`/ecauth/callback` は、`state` が会員のログインで保存した値（`Service/CustomerLoginSession`）と
一致すれば会員として扱い、それ以外は管理者として扱う。会員用が有効で、管理者のログインの途中でも
ないときは `mypage_login` に戻す。`admin_login` に転送すると、管理画面の URL を会員に教えてしまう。

### 会員のパスキーは、別の会員の subject に作らせない

EcAuth は、確認済みのメールアドレスが同じユーザーを 1 つにまとめる。そのまま登録すると、
別の会員としてログインできるパスキーができてしまう。`CustomerPasskeyService` は、パスキーを作る前に
`options.user.id`（subject）を見て、別の有効な会員が使っていれば止める。退会した会員が
使っているときだけ、外して付け替える。

### 会員のメールアドレスを確認済みとするのは、確認リンクを開いたときだけ

`FRONT_ENTRY_ACTIVATE_COMPLETE` は、確認メールが無効の店舗でも `/entry` の送信の中で発火する。
イベントだけで確認済みとすると、他人のメールアドレスで登録した人が、EcAuth でその人のユーザーに
統合される。`EventListener/CustomerEntryListener` はルートが `entry_activate` のときだけ記録し、
パスキーを作る許可を出す。

本体は、仮会員のメールアドレスを変えても確認リンク（`secret_key`）を変えない。そのままだと、変える前の
アドレスの持ち主が、変えた後のアドレスを確認済みにできる。`CustomerChangeListener` がメールアドレスの
変更と同じ保存でリンクを無効にし、管理者に再送を案内する。**お客様用を設定していない店舗でも行う。**
省くと、設定する前に変えた仮会員の古いリンクが残り、設定した後に使えてしまう。この処理が無い版の
プラグインを使っていた間や、プラグインを入れる前に変えた分のリンクは残る。

会員登録のフォーム（`EntryType`）はマイページの会員情報の変更でも使われる。項目はフォームの型を
拡張せず、`FRONT_ENTRY_INDEX_INITIALIZE` で足す。本体の確認画面は入力値を hidden で持つので、
サーバーで作ったパスワードは `PasskeySignupType` が表示の前に消し、送信のたびに作り直す。

確認リンクを開いただけでは、4.2.2 以降はログインしない（4.2.0 / 4.2.1 はログインする）。完了画面の
処理は、ログイン中の会員ではなく、許可に入れた会員 ID を使う。許可はログインしても残るので、別の会員が
ログインしていれば使わせない。CSRF トークンも会員ごとに変え、別の会員の完了画面からは作らせない。

### 会員の退会・変更は、保存のときに見つけて、確定した後に送る

`EventListener/CustomerChangeListener` が Doctrine の `onFlush` で見つけて
`plg_ecauth_login43_customer_sync` に記録し、`CustomerSyncListener` が `kernel.terminate` で送る。
優先度は本体の `TransactionListener`（0）より後にする。確定の前に送ると、変更が取り消された
ときに、有効な会員のパスキーを消してしまう。会員の状態は送る直前にも確かめる
（`CustomerSyncPolicy`）。確かめてから送り終えるまでは、会員の行をロックして変更を待たせる。

設定画面のフォームは管理対象の `Config` に入力値を書き込むので、保存を拒否しても値が残る。応答の後に
動く処理は、`ConnectionSettingsInterface::reload()` で読み直してから使う。省くと、拒否した URL に
Client Secret を送ってしまう。

### パスキーの設定の案内は、マイページのパスワードログインの直後にだけ出す

`Security/PasskeySetupPromptListener` が `LoginSuccessEvent` で、本体が決めた移動先を案内の画面に
差し替える。同時に、パスワードを入れた直後であることを本人確認として、パスキーを作る許可
（`PasskeyCreationGrant`）を出す。**許可は案内を出すときにだけ出す。**ログインのたびに出すと、
ログイン中の端末を触られただけでパスキーを足せる時間が毎回できる。条件は `Service/PasskeySetupPrompt`
にあり、`Tests/Unit/PasskeySetupPromptTest.php` が固定している。

- ブラウザが対応しているかはサーバーから分からないので、ログイン画面のスクリプトが、対応している
  ときだけフォームに `ecauth_passkey_supported` を足す。足すのはマイページのログイン画面だけ。
  購入手続きの途中のログインとパスキーでのログインには付かないので、案内は出ない
- パスキーを作ったことがあるかは `dtb_customer.ecauth_subject` で見る。ログインのたびに EcAuth を
  呼ばない。パスキーをすべて消した会員は空に戻らないので、案内は出ない
- 「今はしない」は Cookie（30 日）に持つ。2 系と揃えるため、DB には持たない
- リスナーは全ファイアウォールで呼ばれるので、`customer` で絞る
- `LoginSuccessEvent` は remember-me の Cookie だけでのログインでも発火する。パスワードの入力を
  本人確認とみなすので、`Security/PasswordLogin` でパスワードを確かめたログインに絞る。絞らないと、
  Cookie を持つだけの人が会員にパスキーを足せる

### 店舗に画面を足すときは `dtb_page` に登録する

登録の無い画面は、4.3 ではヘッダーもフッターも出ず、4.2 では 500 になる。`PluginManager` が
有効化と更新のときに登録する。テンプレートは `@EcAuthLogin43/...` ではなく
`EcAuthLogin43/Resource/template/front/...` で参照する。管理画面のページ管理で編集すると
`app/template/default/` の下の同じ名前に保存されるので、この名前でないと編集が反映されない。

### 既存のテーブルに列を足したら `PluginManager::update()` でも足す

管理画面のアップロードで更新するとき、本体は同じリクエストの中でファイルを差し替えてスキーマを更新する。
その前にプラグインの Entity を読み込み済みなので、**古い定義のままスキーマを作り、列が足されない**
（4.2.3-p2 と 4.3.1-p1 で実測）。列が無いと、更新した直後から店舗の画面が 500 になる。
`Entity/Config` に列を足すときは、`PluginManager` の `CONFIG_COLUMNS` にも書く。
新しいテーブルと、`dtb_customer` などへの trait の列は本体が足す。

更新の確認は、旧版を入れた店舗で管理画面からアップロードして行う。新規導入だけを試しても分からない。

### 店舗の画面で送信ボタンを使うときは、画面を覆う表示を外す

本体の `function.js` は、送信ボタンを押すと `bg-load-overlay` で画面全体を覆う。`fetch` で送る
フォームや、`confirm` でキャンセルしたときは画面を移らないので、`loadingOverlay('hide')` を
呼ばないと何も押せなくなる。

### auth-js は同梱したファイルだけを読み込む

CDN は使わない。`Resource/assets/` は、本体の `PluginService::copyAssets()` が導入時と更新時に
`html/plugin/EcAuthLogin43/assets/` へ配置する。差し替えるときは次の 4 つを一緒に直す
（食い違いは `Tests/Unit/BundledAuthJsTest.php` が検出する）。

1. `Resource/assets/js/ecauth-auth.umd.js`（auth-js の `dist/` からコピー）
2. `Resource/assets/css/ecauth-auth.css`（同上。0.3.0 から）
3. `Resource/auth-js.json`（版、元のコミット、ファイルごとの SHA-256）
4. `services.yaml` の `parameters` の `ecauth_auth_js_version`（読み込む URL に付くキャッシュ対策の値。
   `{version}-{ハッシュの先頭 12 桁}`。ハッシュは `auth-js.json` の `files` の SHA-256 を順につないだ文字列の SHA-256）

npm で公開した版との一致は、リリース時に `deploy.yml` が `.github/scripts/verify-auth-js.sh` で確かめ、
違えばパッケージを作らない。未公開の auth-js を同梱した PR はそのまま CI を通せる。

### 店舗の画面の見た目は、auth-js の部品だけで組む

店舗のデザインは店ごとに違う。`Resource/template/front/` には色や寸法を書かず（`style` 属性と
`<style>` は `BundledAuthJsTest` が落とす）、`ecauth-auth.css` のクラス（`ecauth-ui-*`）と
`EcAuth.ui` で組む。部品の一覧と決まりは auth-js の README と CLAUDE.md にある。

- 本体テーマのクラス（`ec-blockBtn--action` など）を借りない。独自テーマの店舗で無装飾になり、
  標準テーマでは店舗の主ボタンより目立つ
- 文章は `<p>` ではなく `<div>` に入れる。テーマの `p` への指定を受けないため
- 部品の囲み（`.ecauth-ui`）ごとに `EcAuth.ui.applyTone()` を呼ぶ。本体のログイン画面は
  `.ec-login__actions` が白い文字色を持ち、背景は明るいので、継承するだけだと文字が見えない
- 要素の ID は EcAuth リポジトリのプラグイン結合 E2E が使っている。変えるときは E2E も直す
- 差し込む位置は `EcAuth.ui.place()` で決める。店舗がテンプレートに
  `<div data-ecauth-slot="login"></div>`（会員登録の完了画面は `entry-complete`）を置けば、そこに出る

### external_id は `member:{member_id}`、表示名は `user_name`（EcAuthDocs#110）

`register/options` に渡す `external_id` は、EcAuth が発行元（`client_id`）ごとにハッシュ化して
保持し「同じ値なら同じ管理者」と解決するキー。**1.1.0 以前のリリースは `login_id` を送っていた**が、
管理画面から変更できる値なので恒久キーにならず、`Service/B2BExternalId` が組み立てる
`member:{dtb_member.member_id}` に変えた（EcAuthDocs#110 リリース 7）。接頭辞は、旧バージョンが送った数字のみの `login_id`
のハッシュと衝突させないためのもの（形式の根拠はクラスの docblock）。2 系 / 4.0 系プラグインも
同じ形式で、**変えると既存の identity と一致しなくなる**。`Tests/Unit/B2BExternalIdTest.php` で固定。

認証器・パスキー管理画面に表示されるアカウント名（WebAuthn `user.name`）は EcAuth が
`external_id` から作っていたため、`member:1` が表示されないよう `user_name` に `login_id` を
別途渡す（EcAuth#544 で追加された任意項目）。`Tests/specs/passkey_auth.spec.ts` の
「パスキーを新規登録する」が `options.user.name === login_id` を検証している。

移行の挙動: 旧 `hash(login_id)` の identity は EcAuth 側に残り、更新後に管理者が次にパスキーを
追加した時点で `hash(member:{member_id})` の identity が**追加**される（同一 subject の下に共存）。
それまでの間に `ecauth_subject` を失う操作（再インストール・`client_id` 変更）をすると、
`external_id` によるフォールバックが効かず新しい B2BUser が作られ、旧パスキーは再登録になる。

### フォームは「管理対象エンティティ」に直接バインドされる

`ConfigController` は `configRepository->get()` が返す managed entity をそのまま
`createForm()` に渡す。したがって **`handleRequest()` を通した時点で `$Config` の値は
入力値で上書きされている**。「保存前の値」と比較したい場合は `handleRequest()` より前に
退避しておくこと。2 系（配列で設定を持つ）から移植するときに最も間違えやすい点。

なお `flush()` を呼ばずに return する経路では、managed entity を書き換えていても
永続化されない（`TransactionListener` は commit するだけで flush はしない）。
バリデーションエラーで抜ける経路が副作用を残さないのはこのため。

`update_date` は EC-CUBE 本体の `SaveEventSubscriber::preUpdate()` が自動更新するので
明示設定は不要。ただし**これは UnitOfWork 経由のときだけ効く**。DQL の bulk UPDATE で
書き換えると発火しないので、件数が小さいならエンティティを load して書き換える。

### form_widget の attr に id を渡しても上書きされない

`{{ form_widget(form.foo, { attr: { id: 'my-id' } }) }}` と書くと、Symfony が出力する
`id="form_foo"` は消えず **`id` 属性が 2 つ並ぶ**。HTML パーサは先勝ちなので後ろは無視され、
`getElementById('my-id')` は `null` を返す（JS が静かに何もしなくなる）。
テンプレート側から要素を掴むときは `{{ form.foo.vars.id }}` で本来の id を引くこと。

## 管理画面のパスワード認証の無効化

環境変数 `ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN` を有効にすると、管理画面の ID / パスワードに
よるログインを受け付けなくなる（パスキー一本化）。管理者アカウントを不正に作成される
脆弱性を踏んでも、EcAuth 側にパスキーが無いアカウントではログインできない、という狙い。
利用者向けの説明は README.md を参照。

### 切り替えを DB ではなく環境変数に置いている理由

プラグイン設定（`plg_ecauth_login43_config`）に持たせると、**管理画面を乗っ取られた時点で
パスワード認証を戻されてしまい、対策として成立しない**。環境変数はアプリケーションの外側に
あり管理画面から触れないため、乗っ取り後の復帰手段にならない。

同じ理由で「プラグイン未設定ならパスワード認証を許す」といったフォールバックも持たない。
DB を書ける攻撃者が設定を消すだけでパスワード認証を復活できてしまうため。通常の復旧手段は
**「環境変数を無効に戻す」**で、README に明記してある。

設定画面（`config.twig`）はこの状態を**表示するだけ**。フォーム項目を足さないこと。

### 保証の範囲 — プラグインを無効化されると迂回される

**「DB を書き換えてもパスワード認証は戻らない」と書いてはいけない。**プラグインを無効化
できる者は迂回できる（[#61 レビュー指摘](https://github.com/EcAuth/ec-cube4-ecauth/pull/61#discussion_r3828919202)）。

`Eccube\Kernel::configureContainer()` はプラグインの `services.yaml` を有効・無効に関係なく
glob で読むが、`Eccube\DependencyInjection\Compiler\PluginPass` が**無効プラグインの
`Plugin\<Code>\` 名前空間のサービスから全タグを剥がす**（`doctrine.repository_service` のみ例外）。
`kernel.event_subscriber` も剥がれるため、リスナーが登録されなくなる。

環境変数を `1` のまま固定して実測した結果:

| 操作 | POST /admin/login | /admin/ |
|---|---|---|
| プラグイン有効 | 302 → `/admin/login`（拒否） | 302 → login |
| `dtb_plugin.enabled = false` のみ | 302 → `/admin/login`（拒否） | 302 → login |
| 上記 + `cache:clear` | 302 → `/admin/`（ログイン成立） | 200 |

**DB 書き換え単独では迂回できない**（有効・無効はコンテナのコンパイル時に解決されるため）。
迂回には DB 書き込みに加えてキャッシュ再構築＝ファイルシステム / CLI アクセスが要る。
本来の脅威（不正な管理者アカウント作成）への防御は成立しているが、断定表現は使わないこと。

プラグインは Web インストーラーからインストールできることが要件でコア改変も禁止のため、
**この経路はプラグイン内では塞げない。ドキュメント化が正しい対処**であり、「プラグイン外で
強制する」方向へ実装を広げないこと。

### 塞いでいる場所は `CheckPassportEvent`（`Security/AdminPasswordLoginListener`）

ログイン画面のテンプレート（`login_passkey.twig`）が入力欄を隠すのは案内でしかない。
実際に拒否しているのは Symfony の認証パイプラインで、`curl` 等でフォームを経由せずに
POST されても同じように弾く。ルートやパスで判定していないのは、`%eccube_admin_route%` が
サイトごとに変更できるため（パス判定はカスタマイズ済みサイトで素通りする）。

#### 優先度 300 の理由（Symfony 5.4 / 6.4 / 7.x で並びは同じ）

```
2080 LoginThrottlingListener   総当たり制限は従来どおり先に効かせる
1024 UserProviderListener      UserBadge に user loader を差すだけ
 512 CsrfProtectionListener    CSRF 検証も先に通す
→300 AdminPasswordLoginListener
 256 UserCheckerListener       ここで初めて $passport->getUser() が実行される
   0 CheckCredentialsListener  パスワードのハッシュ検証
```

**`UserCheckerListener` より前**に置くのが要点。ユーザー解決の後に拒否すると、存在しない
`login_id` は `UserNotFoundException`（表示は「Bad credentials」）、存在する `login_id` は
「パスワード認証は無効です」となり、**応答の差から login_id の存在を判別できてしまう**
（ユーザー列挙）。解決前に一律で拒否すればどの `login_id` でも同じ応答になり、パスワードの
ハッシュ計算も走らない。

#### ファイアウォール名で絞るのは必須

Symfony は**グローバルに登録された `CheckPassportEvent` リスナーを全ファイアウォールの
ディスパッチャへ複製する**（SecurityBundle の `RegisterGlobalSecurityEventListenersPass`）。
つまり EC サイトのフロント会員ログイン（`customer` ファイアウォール）でも本リスナーが動く。
`admin` で絞り損ねると**会員が誰もログインできなくなる**。リグレッションテストは
`Tests/specs/disable_admin_password.spec.ts` の「EC サイトのフロント会員ログインは影響を
受けない」。

判定表そのものは EC-CUBE 非依存の `Service/AdminPasswordLoginPolicy` に切り出してあり、
`Tests/Unit/AdminPasswordLoginPolicyTest.php` が固定している。

### 認証失敗の文言は `validators` ドメインに置く

`@admin/login.twig` は `{{ error.messageKey|trans(error.messageData, 'validators') }}` で
描画する。`messages.ja.yaml` に書いてもキーがそのまま画面に出るだけなので、
`Resource/locale/validators.ja.yaml` 側に置くこと。

### E2E は専用ジョブで動かす

他の E2E はパスワードで管理画面にログインするため、無効化状態と同じコンテナには同居
できない。env だけ差し替えてコンテナを作り直す手も使えない（DB は volume で残るのに
プラグインの導入状態はコンテナ側にしか無く、`docker-entrypoint.sh` の
`eccube:plugin:enable` が「既に有効」で落ちて Apache が起動しない）。CI では
`.github/workflows/playwright.yml` の `e2e-password-login-disabled` ジョブが
クリーンな環境を立てて `disable_admin_password.spec.ts` だけを流す。

ローカルで再現する場合:

```bash
docker compose down -v
ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN=1 docker compose up -d --build
E2E_ADMIN_PASSWORD_LOGIN_DISABLED=1 pnpm exec playwright test Tests/specs/disable_admin_password.spec.ts
```

なお EC-CUBE の `login_throttling` は既定で 5 回 / 30 分（`login_id` + IP 単位）。
spec の中で管理者ログインを失敗させる回数を増やすと、リトライ込みで上限に当たり
「パスワード認証は無効」ではなく試行制限のエラーになるので注意。

## オーナーズストアの商品ページを更新するとき

オーナーズストアの商品ページ（`composer.json` の `extra.id` = 3557）にある
「詳細説明 / 詳細コメント」欄は**制約が多い**。リリースノートや README をそのまま
コピペすると崩れるので、以下を踏まえて書き直すこと。

### 改行は nl2br で `<br />` になる

入力した改行はすべて `<br />` に変換されて出力される。HTML をインデントしたり
ブロック要素ごとに改行して貼ると、**要素の間に余計な空行が大量に入る**。

→ **改行を 1 つも含まない 1 行の HTML として書く**。改行したい箇所だけ `<br />` を明示する。

### Markdown は展開されない

`#### 見出し` / `**強調**` / バッククォート / `> 引用` は、そのまま文字として画面に出る。
リリースノートを流用するときは必ず HTML へ変換すること。

### 使えるタグは限られる（`<code>` は弾かれる）

保存時にホワイトリスト検証があり、弾かれるとこのエラーになる。

```
※ 詳細説明 / 詳細コメント1に許可されていないタグ [code], [code], ... が含まれています。
```

2026-08 時点で**通ることを確認したタグ**: `div` / `p` / `strong` / `ul` / `li` / `br` / `a`。
`<code>` は不可。`style` 属性は保持される。

`<code>` の代替は `<strong>` にインラインスタイルを当て、`font-weight:normal` で
太字を打ち消してコードチップを再現する。

```html
<strong style="background:#f4f4f4;color:#c7254e;padding:2px 6px;border-radius:3px;font-family:Consolas,Monaco,monospace;font-size:13px;font-weight:normal;">ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN</strong>
```

新しいタグを使いたくなったら、まず 1 つだけ入れて保存し、弾かれないか確かめること。
エラーは**弾かれたタグ名を列挙してくれる**ので切り分けは容易。

### CSS クラスに頼らずインラインスタイルで書く

ストア側の CSS クラス名は不明で、変わる可能性もある。すべてインラインスタイルで指定する。
`style` が将来除去されても `<strong>` の強調と `<ul>` の箇条書きは残るので、読める状態に
劣化するだけで済む。

**`<ul>` には `list-style:disc` を明示する。** EC-CUBE 系の CSS は `li { list-style:none }`
を当てていることが多く、指定しないと箇条書きの点が消える。

見出しは `<h4>` / `<h5>` を使わない（ストア側 CSS の影響を受ける）。`<div>` にインライン
スタイルで代用する。EC-CUBE のブランド色は `#fc0`（黄）と `#353a4e`（ダークネイビー）。

```html
<div style="margin:26px 0 10px;padding-left:12px;border-left:4px solid #fc0;font-size:16px;font-weight:bold;color:#353a4e;">設定方法</div>
```

### 手順のコード例は「そのままコピペできる形」にする

`echo 'FOO=1' >> .env` のようなシェルコマンドを載せると、**利用者がその行ごと `.env` に
貼り付ける**。追記させたい 1 行だけを示すこと。

```
NG: echo 'ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN=1' >> .env
OK: ECAUTH_DISABLE_ADMIN_PASSWORD_LOGIN=1
```

同じ理由で、取りうる値を網羅的に列挙しない（`1` / `true` / `on` / `yes` のいずれか…）。
「有効にするには 1 行追記」「戻すには `0` にするか行を削除」の 2 択に絞る方が事故が少ない。

### HTML 特殊文字は実体参照にする

`>` を含む文（「管理画面 > 設定 > EcAuth」など）は `&gt;`、シングルクォートは `&#39;` に置き換える。

### 文章を書くときの観点

- **既定の挙動を先に書く**。「既定では従来どおりパスワードでログインできます」の一文が
  ないと、既存利用者がアップグレードを躊躇する
- **ロックアウトしうる設定は警告ボックスで囲む**（背景 `#fff8e6` / 枠 `#f0c36d` 等）
- 商品ページはセクションごとに「タイトル」「自由記入」「画像」の 3 枠がある。
  自由記入の冒頭にセクションタイトルと同じ見出しを書くと**重複するので書かない**

## セキュリティ注意事項

- client_secret はサーバーサイドのみ。JS に渡さない
- CSRF トークンはフォームと AJAX 両方で送信
- state パラメータは hash_equals() で検証、使い捨て削除
- WebAuthn は HTTPS 必須。HTTP 時はボタン非表示
- デプロイ先 URL を issue/PR/README に含めないこと
- パスワード認証の無効化は環境変数のみで切り替える。設定画面（DB）に移さないこと
  （上記「管理画面のパスワード認証の無効化」参照）
- **コールバックで `TokenStorage::setToken()` を使わない**（#45）。`/ecauth/callback` は
  admin firewall の pattern (`^/%eccube_admin_route%/`) にマッチせず customer firewall (`^/`)
  配下で処理されるため、TokenStorage に Member を載せると customer firewall の
  `ContextListener` がレスポンス時に `_security_customer` へ書き出し、会員がマイページに
  入れなくなる。管理者セッションは `$session->set('_security_admin', serialize($token))` で
  確立する（リダイレクト先の管理画面リクエストで admin firewall が復元する）。
  「Symfony の作法に合わせる」等の理由で `setToken()` に戻さないこと。
  リグレッションテスト: `Tests/specs/passkey_auth.spec.ts` の `#45:` で始まる test
