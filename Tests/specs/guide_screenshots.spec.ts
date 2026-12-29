import { test, expect, Page } from '@playwright/test';
import path from 'node:path';

/**
 * 導入ガイド（https://ec-auth.io/guide/）に載せる、管理画面のスクリーンショットを撮る。
 * ふだんの E2E では動かさない。CI では他の spec が終わったあとに GUIDE_SHOTS=1 で動かし、
 * guide-screenshots/ を artifact に上げる。画像は ecauth-website の static/images/guide/ に置く。
 *
 *   GUIDE_SHOTS=1 pnpm exec playwright test Tests/specs/guide_screenshots.spec.ts
 *
 * 画像に実際の接続情報を写さない。Client ID の欄は見本の値で上書きしてから撮り、
 * 「高度な設定」（EcAuth URL）は開かない。
 */
const ADMIN_URL = '/admin';
const LOGIN_ID = process.env.ADMIN_LOGIN_ID || 'admin';
const PASSWORD = process.env.ADMIN_PASSWORD || 'password';
const ECAUTH_BASE_URL = process.env.ECAUTH_BASE_URL || '';
const CLIENT_ID = process.env.CLIENT_ID || '';
const CLIENT_SECRET = process.env.CLIENT_SECRET || '';

const OUT = path.join(__dirname, '..', '..', 'guide-screenshots');
const SAMPLE_CLIENT_ID = 'ec-example-jp-0123456789abcdef0123456789abcdef';
const SAMPLE_FRONT_CLIENT_ID = 'ec-example-jp-front-fedcba9876543210fedcba9876543210';

const login = async (page: Page): Promise<void> => {
  await page.goto(`${ADMIN_URL}/login`);
  await page.fill('input[name="login_id"]', LOGIN_ID);
  await page.fill('input[name="password"]', PASSWORD);
  await page.click('button[type="submit"]');
  await page.waitForURL(`**${ADMIN_URL}/**`);
};

const card = (page: Page, header: string) =>
  page.locator('.c-primaryCol .card').filter({
    has: page.locator('.card-header', { hasText: new RegExp(`^\\s*${header}\\s*$`) }),
  });

test.describe.serial('導入ガイドのスクリーンショット', () => {
  test.skip(process.env.GUIDE_SHOTS !== '1', 'GUIDE_SHOTS=1 のときだけ撮る');
  test.use({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 });

  test('ログイン画面', async ({ page }) => {
    await page.goto(`${ADMIN_URL}/login`);
    await expect(page.locator('#ecauth-passkey-login')).toBeVisible();
    // ページ全体だと余白が大きいので、ログインの枠だけを撮る
    await page.locator('.bg-white', { has: page.locator('#form1') }).screenshot({
      path: path.join(OUT, 'eccube4-admin-login.png'),
    });
  });

  test('EcAuth 設定', async ({ page }) => {
    page.on('dialog', (dialog) => dialog.accept().catch(() => {}));
    await login(page);
    await page.goto(`${ADMIN_URL}/ecauth_login43/config`);

    // 接続設定を保存すると「次のステップ」にボタンが出る。接続情報が無い環境では保存せず、
    // 保存前の表示のまま撮る。
    if (ECAUTH_BASE_URL && CLIENT_ID && CLIENT_SECRET) {
      await page.fill('input[name="config[client_id]"]', CLIENT_ID);
      await page.fill('input[name="config[client_secret]"]', CLIENT_SECRET);
      await page.click('button[data-bs-toggle="collapse"][data-bs-target="#ecauth-advanced-settings"]');
      await expect(page.locator('#ecauth-advanced-settings')).toHaveClass(/show/);
      await page.fill('input[name="config[ecauth_base_url]"]', ECAUTH_BASE_URL);
      await page.click('button.btn-ec-conversion[type="submit"]');
      await expect(page.locator('.alert-success')).toContainText('設定を保存しました');
      await page.goto(`${ADMIN_URL}/ecauth_login43/config`);
    }

    // 実際の Client ID を写さない
    await page.fill('input[name="config[client_id]"]', SAMPLE_CLIENT_ID);
    await page.fill('input[name="config[front_client_id]"]', SAMPLE_FRONT_CLIENT_ID);
    await page.locator('input[name="config[front_client_id]"]').blur();
    // 画面下に固定される「戻る / 登録」の帯と Symfony のツールバーが、撮る要素に重なる
    await page.addStyleTag({ content: '.c-conversionArea, .sf-toolbar { display: none !important; }' });

    await card(page, 'EcAuth 接続設定').screenshot({ path: path.join(OUT, 'eccube4-config-admin.png') });
    await page.locator('#ecauth-front-settings').screenshot({ path: path.join(OUT, 'eccube4-config-front.png') });
    await card(page, '次のステップ').screenshot({ path: path.join(OUT, 'eccube4-config-next-step.png') });
  });

  test('パスキー管理', async ({ page }) => {
    await login(page);
    await page.goto(`${ADMIN_URL}/ecauth/passkey/`);
    await expect(page.locator('#ecauth-passkey-add')).toBeVisible();
    // 撮るのは、パスキーを登録する前の表示。パスワードでログインした管理者には一覧が出ず、
    // 「パスキーでログインしてください」の案内が出る（PasskeyController::index）。導入中の管理者が
    // 最初に見るのがこの画面で、ガイドでは「パスキーを追加」の場所を示すのに使う。
    // 一覧が並んだ画像に変えるときは、ガイドの説明も合わせて直す。
    await expect(page.locator('.c-primaryCol')).toContainText('パスキー一覧を表示するには');
    await page.locator('.c-primaryCol').screenshot({ path: path.join(OUT, 'eccube4-passkey-list.png') });

    await page.click('#ecauth-passkey-add');
    await expect(page.locator('#ecauth-password-modal .modal-content')).toBeVisible();
    await page.locator('#ecauth-password-modal .modal-content').screenshot({
      path: path.join(OUT, 'eccube4-passkey-password.png'),
    });
  });
});
