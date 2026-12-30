// VirtueMart for the end-to-end tests.
export default function virtuemart({ site, sql, open, admin, env, shot, assert, equal }) {
  const method = () => sql("select max(virtuemart_paymentmethod_id) from jos_virtuemart_paymentmethods where payment_element='turmite'");
  const params = (from, to) => sql(`update jos_virtuemart_paymentmethods set payment_params=replace(payment_params, '${from}', '${to}') where payment_element='turmite'`);

  return {
    states: { waiting: 'P', paid: 'C', hold: 'P', canceled: 'X', refunded: 'R' },
    // A text that each product in the cart has.
    product: 'SKU',

    async settings() {
      const page = await admin();
      page.on('dialog', (dialog) => dialog.accept());
      if (sql('select count(*) from jos_virtuemart_products') === '0') {
        sql(`update jos_virtuemart_configs set config = replace(config, 'dangeroustools=0', 'dangeroustools="1"')`);
        await page.goto(`${site}/administrator/index.php?option=com_virtuemart&view=updatesmigration`);
        await page.getByText('do a fresh install with sample data').first().click();
        await page.getByText('Dropped virtuemart table').waitFor();
        // The sample data is made again, so the order IDs start at 1 again.
        sql(`alter table jos_virtuemart_orders auto_increment = ${(Number(new URL(site).port) % 100) * 1000}`);
      }
      // Without a shipping method, VirtueMart offers no payment method. The demo data has one, but its plugin is off.
      sql("update jos_extensions set enabled=1 where element='weight_countries' and folder='vmshipment'");
      sql("delete from jos_virtuemart_paymentmethods where payment_element='turmite'");
      const save = async () => {
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await page.locator('#system-message-container').getByText('Payment Method successfully saved').waitFor();
      };
      await page.goto(`${site}/administrator/index.php?option=com_virtuemart&view=paymentmethod&task=add`);
      await page.fill('#payment_name', 'Crypto');
      await page.locator('#payment_jplugin_id').evaluate((select) => {
        select.value = [...select.options].find((option) => option.text.includes('Turmite Crypto Payments for VirtueMart')).value;
      });
      await page.locator('#published0').check({ force: true });
      await save();
      await page.goto(`${site}/administrator/index.php?option=com_virtuemart&view=paymentmethod&task=edit&cid[]=${method()}`);
      await page.locator('#payment_desc').evaluate((field) => (field.value = 'Pay with cryptocurrency. The next page shows the amount and the address.'));
      // The fields are on the second tab.
      for (const [name, value] of [['url', `${env.TURMITE_URL}/`], ['api_key', env.TURMITE_API_KEY], ['ipn_secret', env.TURMITE_IPN_SECRET]]) {
        await page.locator(`#params_${name}`).evaluate((field, text) => (field.value = text), value);
      }
      await save();
      equal(await page.locator('#params_api_key').getAttribute('type'), 'password', 'type of the key field');
      await page.getByText('Configuration', { exact: true }).last().click().catch(() => {});
      await shot(page, 'settings');
      await page.context().close();
    },

    async checkout(o, width) {
      o.page = await open(width);
      o.email = `ada-${process.pid}-${Date.now()}-${Math.random().toString(36).slice(2, 6)}@example.com`;
      await o.page.goto(`${site}/index.php/component/virtuemart/headpiece/cowboy-hat-detail?Itemid=101`);
      await o.page.waitForLoadState('load');
      await Promise.all([o.page.waitForResponse((r) => r.request().method() === 'POST' && /cart|virtuemart/.test(r.url())), o.page.locator('[name=addtocart]').first().click()]);
      await o.page.goto(`${site}/index.php?option=com_virtuemart&view=user&task=editaddresscart&addrtype=BT`);
      const values = { first_name: 'Ada', last_name: 'Miller', address_1: '1 Main Street', zip: '98101', city: 'Seattle', email: o.email, username: o.email, name: 'Ada Miller', password: 'Turmite-testbed-1', password2: 'Turmite-testbed-1' };
      for (const [name, value] of Object.entries(values)) await o.page.fill(`#${name}_field`, value);
      for (const [name, value] of [['country', 'United States'], ['state', 'Washington']]) {
        await o.page.locator(`#virtuemart_${name}_id_field option`, { hasText: value }).first().waitFor({ state: 'attached' });
        await o.page.locator(`#virtuemart_${name}_id_field`).evaluate((select, text) => {
          select.value = [...select.options].find((option) => option.text.trim() === text).value;
          window.jQuery(select).trigger('change').trigger('chosen:updated');
        }, value);
      }
      await o.page.getByRole('button', { name: 'Register And Checkout' }).click();
      await o.page.getByText('Registration Complete!').waitFor();
      await o.page.goto(`${site}/index.php?option=com_virtuemart&view=cart`);
      const methods = o.page.locator('input[name=virtuemart_paymentmethod_id]');
      await methods.first().waitFor({ state: 'attached' });
    },
    async confirm(o) {
      const submitted = () => o.page.waitForLoadState('networkidle');
      const shipment = o.page.locator('input[name=virtuemart_shipmentmethod_id]').first();
      if (!(await shipment.isChecked())) await shipment.check({ force: true }).then(submitted);
      const radio = o.page.locator(`#payment_id_${method()}`);
      if (!(await radio.isChecked())) await radio.check({ force: true }).then(submitted);
      if (!(await o.page.locator('#tos').isChecked())) await o.page.locator('#tos').check({ force: true });
      await submitted();
      await o.page.locator('#checkoutFormSubmit').click();
    },
    methodCount: (o) => o.page.locator(`#payment_id_${method()}`).count(),

    find: (o) =>
      sql(`select o.virtuemart_order_id, o.order_number, p.payment_order_total, lower(p.payment_currency), o.order_pass from jos_virtuemart_orders o join jos_virtuemart_order_userinfos u using (virtuemart_order_id) join jos_virtuemart_payment_plg_turmite p using (virtuemart_order_id) where u.email='${o.email}' order by 1 desc, p.id desc limit 1`),
    status: (o) => sql(`select order_status from jos_virtuemart_orders where virtuemart_order_id=${o.id}`),
    changes: (o, status) => sql(`select count(*) from jos_virtuemart_order_histories where virtuemart_order_id=${o.id} and order_status_code='${status}' and comments like '%finished%'`),
    history: (o) => sql(`select group_concat(coalesce(comments, '') separator ' / ') from jos_virtuemart_order_histories where virtuemart_order_id=${o.id}`),
    reference: (o) => /Turmite payment (\d+): finished/.exec(sql(`select comments from jos_virtuemart_order_histories where virtuemart_order_id=${o.id} and order_status_code='C' order by 1 limit 1`))?.[1],
    returnUrl: (o) => `${site}/index.php?option=com_virtuemart&view=vmplg&pm=${method()}&task=pluginResponseReceived&on=${o.number}&op=${o.token}`,
    ipnUrl: () => `${site}/index.php?option=com_virtuemart&view=vmplg&pm=${method()}&task=notify&tmpl=component`,
    texts: { waiting: 'The payment is not confirmed yet.', partial: 'We received only a part of the amount.', paid: 'We received your crypto payment.' },
    canceledAfterReturn: 'P',
    orderPage: (o) => `${site}/administrator/index.php?option=com_virtuemart&view=orders&task=edit&virtuemart_order_id=${o.id}`,
    breakSettings: () => params('tm_', 'xx_'),
    repairSettings: () => params('xx_', 'tm_'),
    clearUrl: () => params('localhost', 'localhost?'),
    restoreUrl: () => params('localhost?', 'localhost'),
    // 144 is the US dollar, 0 the currency of the shop.
    setCurrency: (dollar) => params(`payment_currency="${dollar ? 0 : 144}"`, `payment_currency="${dollar ? 144 : 0}"`),
  };
}
