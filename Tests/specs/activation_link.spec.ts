import { test, expect, Page } from '@playwright/test';

/**
 * 仮会員のメールアドレスを変えたら、お客様用の接続設定が無い店舗でも、前の確認リンクを無効にする。
 *
 * 無効にしないと、後でお客様用を設定したときに、変える前のアドレスに届いたリンクで、変えた後の
 * アドレスが確認済みになる。リンクの値は画面に出ないので、無効にしたときに出る案内で確かめる。
 *
 * お客様用を一度も設定していない状態で動かす必要があるので、設定を保存する plugin_config.spec.ts より
 * 前（ファイル名の順）に置く。
 */
const ADMIN_URL = '/admin';
const LOGIN_ID = process.env.ADMIN_LOGIN_ID || 'admin';
const PASSWORD = process.env.ADMIN_PASSWORD || 'password';
const RENEWED = 'お送り済みの確認メールのリンクは使えなくなりました';

const save = async (page: Page): Promise<void> => {
  await page.locator('#customer_form button[type="submit"].btn-ec-conversion').click();
  await expect(page.locator('.alert-success')).toContainText('保存しました');
};

test('お客様用が未設定でも、仮会員のメールアドレスを変えると確認リンクを無効にする', async ({ page }) => {
  await page.goto(`${ADMIN_URL}/login`);
  await page.fill('input[name="login_id"]', LOGIN_ID);
  await page.fill('input[name="password"]', PASSWORD);
  await page.click('button[type="submit"]');
  await page.waitForURL(`**${ADMIN_URL}/**`);

  const id = Date.now();
  const field = (name: string) => page.locator(`[name="admin_customer${name}"]`);
  await page.goto(`${ADMIN_URL}/customer/new`);
  await field('[name][name01]').fill('仮');
  await field('[name][name02]').fill('会員');
  await field('[kana][kana01]').fill('カリ');
  await field('[kana][kana02]').fill('カイイン');
  await field('[postal_code]').fill('5300001');
  await field('[address][pref]').selectOption({ label: '大阪府' });
  await field('[address][addr01]').fill('大阪市北区');
  await field('[address][addr02]').fill('梅田1-1');
  await field('[phone_number]').fill('0612345678');
  await field('[email]').fill(`before-${id}@example.com`);
  for (const input of await page.locator('#customer_form input[type="password"]').all()) {
    await input.fill('Passw0rd1234');
  }
  await field('[status]').selectOption({ label: '仮会員' });
  await save(page);
  await expect(page.getByText(RENEWED)).toHaveCount(0);

  await field('[email]').fill(`after-${id}@example.com`);
  await save(page);
  await expect(page.getByText(RENEWED)).toBeVisible();
});
