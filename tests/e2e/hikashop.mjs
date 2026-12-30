// HikaShop for the end-to-end tests.
export default function hikashop({ site, sql, open, admin, env, shot, assert }) {
  const settings = '/administrator/index.php?option=com_hikashop&ctrl=plugins&plugin_type=payment&task=edit&name=turmite&subtask=';
  const field = (name) => `#data_payment_payment_params_${name}`;
  const params = () => sql('select payment_params from jos_hikashop_payment');

  return {
    states: { waiting: 'created', paid: 'confirmed', hold: 'pending', canceled: 'cancelled', refunded: 'refunded' },

    async settings() {
      const page = await admin();
      sql('delete from jos_hikashop_payment');
      await page.goto(site + settings + 'edit');
      const save = async (message) => {
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await page.locator('#system-message-container').getByText(message).waitFor();
      };
      await page.fill(field('url'), 'ftp://nope');
      await save('The Turmite URL must look like');
      await page.goto(`${site}${settings}payment_edit&payment_id=${sql('select max(payment_id) from jos_hikashop_payment')}`);
      await page.fill(field('url'), `${env.TURMITE_URL}/`);
      await page.fill(field('api_key'), env.TURMITE_API_KEY);
      await save('Customers see this payment method when');
      await page.fill(field('ipn_secret'), env.TURMITE_IPN_SECRET);
      await page.locator('label[for=data_payment_payment_published1]').click();
      await save('Successfully Saved');
      const html = await page.content();
      assert(!html.includes(env.TURMITE_API_KEY) && !html.includes(env.TURMITE_IPN_SECRET), 'the page has no secret');
      await save('Successfully Saved');
      for (const value of [`"${env.TURMITE_URL}"`, env.TURMITE_API_KEY, env.TURMITE_IPN_SECRET]) assert(params().includes(value), 'saved settings');
      await shot(page, 'settings');
      await page.context().close();
    },

    /** Goes to the last step of the checkout. */
    async checkout(o, width) {
      o.page = await open(width);
      o.email = `ada-${process.pid}-${Date.now()}-${Math.random().toString(36).slice(2, 6)}@example.com`;
      await o.page.goto(`${site}/index.php?option=com_hikashop&ctrl=product&task=show&cid=1`);
      await Promise.all([o.page.waitForResponse((r) => /cart|updatecart/i.test(r.url()) && r.request().method() === 'POST'), o.page.getByText('Add to cart').first().click()]);
      await o.page.goto(`${site}/index.php?option=com_hikashop&ctrl=checkout`);
      const values = {
        register_name: 'Ada Miller', register_username: o.email, register_email: o.email, register_password: 'Turmite-testbed-1', register_password2: 'Turmite-testbed-1',
        address_firstname: 'Ada', address_lastname: 'Miller', address_street: '1 Main Street', address_post_code: '69001', address_city: 'Lyon', address_telephone: '5550100',
      };
      for (const [name, value] of Object.entries(values)) await o.page.fill(`#${name}`, value);
      await o.page.click('#hikashop_register_form_button');
      await o.page.locator('#register_email').waitFor({ state: 'detached' });
      await o.page.locator('input[id*=turmite]').first().waitFor();
    },
    async confirm(o) {
      await o.page.locator('input[id*=turmite]').first().check();
      await o.page.waitForTimeout(500);
      await o.page.click('#hikabtn_checkout_next');
    },
    methodCount: (o) => o.page.locator('input[id*=turmite]').count(),

    find: (o) =>
      sql(`select o.order_id, o.order_number, o.order_full_price, 'eur', o.order_token from jos_hikashop_order o join jos_hikashop_user u on u.user_id=o.order_user_id where u.user_email='${o.email}' order by 1 desc limit 1`),
    status: (o) => sql(`select order_status from jos_hikashop_order where order_id=${o.id}`),
    changes: (o, status) => sql(`select count(*) from jos_hikashop_history where history_order_id=${o.id} and history_type='payment' and history_new_status='${status}' and history_data like '%finished%'`),
    history: (o) => sql(`select group_concat(coalesce(history_data, '') separator ' / ') from jos_hikashop_history where history_order_id=${o.id}`),
    reference: (o) => /"turmite_payment_id";s:\d+:"(\d+)"/.exec(sql(`select order_payment_params from jos_hikashop_order where order_id=${o.id}`))?.[1],
    returnUrl: (o) => `${site}/index.php?option=com_hikashop&ctrl=checkout&task=after_end&order_id=${o.id}&order_token=${o.token}`,
    ipnUrl: () => `${site}/index.php?option=com_hikashop&ctrl=checkout&task=notify&notif_payment=turmite&tmpl=component&notif_id=${sql('select max(payment_id) from jos_hikashop_payment')}`,
    texts: { waiting: 'The payment is not confirmed yet.', partial: 'We received only a part of the amount.', paid: 'Paid' },
    stock: () => Number(sql('select product_quantity from jos_hikashop_product where product_id=1')),
    canceledAfterReturn: 'cancelled',
    orderPage: (o) => `${site}/administrator/index.php?option=com_hikashop&ctrl=order&task=edit&order_id=${o.id}`,
    breakSettings: () => sql(`update jos_hikashop_payment set payment_params=replace(payment_params, 'tm_', 'xx_')`),
    repairSettings: () => sql(`update jos_hikashop_payment set payment_params=replace(payment_params, 'xx_', 'tm_')`),
    clearUrl: () => sql(`update jos_hikashop_payment set payment_params=replace(payment_params, 's:${env.TURMITE_URL.length}:"${env.TURMITE_URL}"', 's:0:""')`),
    restoreUrl: () => sql(`update jos_hikashop_payment set payment_params=replace(payment_params, 's:3:"url";s:0:""', 's:3:"url";s:${env.TURMITE_URL.length}:"${env.TURMITE_URL}"')`),
  };
}
