<?php declare(strict_types=1);

namespace TaxApiMouser\WordPress;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Import\StoredSecret;
use Taxmod\WordPress\Import\StoredSecrets;
use TaxApiMouser\Core\MouserApiError;
use TaxApiMouser\Core\MouserMailParser;
use Taxmod\Core\Import\Mail\ShopMailParser;

/**
 * The boundary: registers the Mouser mail reader with Taxmod Mail (filter `taxmail_parsers`), a tab on the modeller's
 * Configuration page with the API key and a test search, and the search as offers for the purchasing page of Taxmod
 * Stock (filter `taxmod_supplier_offers`, D-1027 E6).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */
final class Plugin
{
    public const VERSION = '0.1.18';
    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot
     * drift. A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     */
    public const MIN_MODELLER = '0.2.413';
    public const TAB     = 'mouser';

    public static function boot(): void
    {
        add_action('plugins_loaded', static function (): void {
            load_plugin_textdomain('taxapimouser', false, dirname(plugin_basename(dirname(__DIR__, 2) . '/wp-tax-api-mouser.php')) . '/languages');

            // The contract lives in the modeller (MIN_MODELLER or later); without it there is nothing to register with.
            // D-1501: the settings tab draws its fields with ListPage::field, which the modeller has from 0.2.174 on; D-1661: its
            // button is ListPage::button with `action`, from 0.2.304 on; ListPage::breaks from 0.2.413 (Prüftor: set to the modeller release that brings it).
            if (! class_exists(ShopMailParser::class) || ! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
                add_action('admin_notices', static fn () => print '<div class="notice notice-warning"><p><strong>Taxmod Mouser:</strong> '
                    . esc_html(sprintf(
                        /* translators: %s: the oldest Taxonomy Modeller version this module runs with */
                        __('needs the Taxonomy Modeller %s or later and Taxmod Mail 0.6.0 or later.', 'taxapimouser'),
                        self::MIN_MODELLER
                    )) . '</p></div>');

                return;
            }

            // D-1027 E6: Mouser's offers for a position of a demand, when a key is there.
            add_filter('taxmod_supplier_offers', [self::class, 'offers'], 10, 4);
            // Stefan 12.12.: a draft of Taxmod Stock into a Mouser cart, with the order key; the order he places at Mouser.
            add_filter('taxmod_supplier_cart', [self::class, 'cart'], 10, 3);

            $reader = new MouserMailParser(self::VERSION);
            add_filter('taxmail_parsers', static fn (array $parsers): array => [...$parsers, $reader]);
            add_filter('taxmod_config_tabs', static fn (array $tabs): array => $tabs + [self::TAB => [
                'title'   => 'Mouser',
                'version' => self::VERSION,
                'reader'  => $reader,
                'guide'   => self::guide(...),
                'render'  => static fn (): string => self::render(),
                'save'    => static fn (array $post): bool => self::save($post),
            ]], 30);
        });
    }

    /**
     * Stefan 30.12. «habe als Shop nur TME ausgewiesen, dann sollte er auch nur TME suchen», for every shop: Taxmod Stock names the shops it asks
     * (fourth argument of `taxmod_supplier_offers`, the firms' names, e.g. «Mouser Germany»); none named asks every shop.
     *
     * @param list<mixed> $shops
     */
    public static function asked(array $shops, string $merchant): bool
    {
        // Prüftor 30.12.: the firms are named «Digi-Key Electronics», «Farnell (element14)», «TME Germany» — the firm's first
        // words, without spaces and signs, are the shop's name («Mousertronic» is not «Mouser»).
        $merchant = (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($merchant));

        foreach ($shops as $shop) {
            $joined = '';

            foreach (preg_split('/[^a-z0-9]+/', mb_strtolower((string) $shop), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $joined .= $word;

                if ($merchant !== '' && $joined === $merchant) {
                    return true;
                }
            }
        }

        return $shops === [];
    }

    /**
     * Mouser's offers appended to those of other suppliers; without a key or on a refusal there are none, and the reason
     * goes along under `errors` so the page can say it.
     *
     * @param array<string, mixed> $offers `list` of offers plus optional `errors` (merchant => text)
     * @return array<string, mixed>
     */
    public static function offers(mixed $offers, string $query, mixed $quantity = 1, mixed $shops = []): array
    {
        $offers = is_array($offers) ? $offers : [];

        if (! self::asked(is_array($shops) ? $shops : [], \TaxApiMouser\Core\MouserSearch::MERCHANT)) {
            return $offers;
        }
        $key    = self::keys();

        // D-1713: without the modeller's limited port no call goes out unbraked.
        // Stefan 07.12. «da kommt aber nichts»: a supplier that does not ask says why, instead of an empty page.
        if (! Transport::available()) {
            $offers['notes']['Mouser'] = __('not asked — the Taxonomy Modeller is too old for limited calls', 'taxapimouser');

            return $offers;
        }

        if ($key->values() === null) {
            $offers['notes']['Mouser'] = __('not asked — no API key stored (Configuration › Mouser)', 'taxapimouser');

            return $offers;
        }

        try {
            $offers['list'] = [...(array) ($offers['list'] ?? []), ...(new MouserClient($key))->search($query)];
        } catch (MouserApiError $e) {
            $offers['errors']['Mouser'] = self::message($e);
        }

        return $offers;
    }

    /**
     * `taxmod_supplier_cart`: the rows of a draft of «Mouser …» into a new Mouser cart. Another merchant's draft, or an answer
     * already given, passes through; without an order key the answer says so.
     *
     * @param list<array{number: string, quantity: float|int|string, ref?: string}> $rows
     * @return mixed null (not Mouser) or array{cart_key?, url?, total?, currency?, items?, errors: list<string>}
     */
    public static function cart(mixed $answer, string $merchant, array $rows): mixed
    {
        $name = mb_strtolower(trim($merchant));

        if ($answer !== null || ($name !== 'mouser' && ! str_starts_with($name, 'mouser '))) {
            return $answer;
        }

        if (self::orderKeys()->values() === null) {
            return ['errors' => [__('no order key stored (Logistik › Einstellungen › Mouser)', 'taxapimouser')]];
        }

        if (! Transport::available()) {
            return ['errors' => [__('the Taxonomy Modeller is too old for limited calls', 'taxapimouser')]];
        }

        try {
            $cart = (new MouserClient(self::orderKeys()))->cart($rows);
        } catch (MouserApiError $e) {
            return ['errors' => [self::message($e)]];
        }

        return $cart + ['url' => 'https://www.mouser.de/Cart/?cartKey=' . rawurlencode((string) $cart['cart_key'])];
    }

    /** The key (never shown again once stored) and a test search, which writes nothing. */
    private static function render(): string
    {
        $key  = self::keys();
        $html = '<h3>' . esc_html__('API', 'taxapimouser') . '</h3>';

        if ($key->broken()) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('The stored key no longer opens — the salts in wp-config.php changed. Enter it again.', 'taxapimouser') . '</p></div>';
        }

        $html .= $key->fromConstant()
            ? '<p>' . esc_html__('The key comes from TAXMOUSER_API_KEY in wp-config.php.', 'taxapimouser') . '</p>'
            : ListPage::settings([
                ['label' => __('API key', 'taxapimouser'), 'control' => ListPage::field(InputKind::Secret, 'taxapimouser_key', '', ['id' => 'taxapimouser_key', 'size' => 40, 'placeholder' => $key->isStored() ? __('stored — leave empty to keep it', 'taxapimouser') : '']), 'for' => 'taxapimouser_key', 'hint' => __('From My Mouser › APIs. It is stored encrypted. This is the search key.', 'taxapimouser')],
                ...($key->isStored() ? [['label' => __('Delete the stored key', 'taxapimouser'), 'control' => ListPage::field(InputKind::Flag, 'taxapimouser_forget')]] : []),
            ]);
        $order = self::orderKeys();
        // Stefan 12.12.: the second key of My Mouser › APIs, for the cart (the order itself is placed at Mouser).
        $html .= $order->fromConstant()
            ? '<p>' . esc_html__('The order key comes from TAXMOUSER_ORDER_KEY in wp-config.php.', 'taxapimouser') . '</p>'
            : ListPage::settings([
                ['label' => __('Order API key', 'taxapimouser'), 'control' => ListPage::field(InputKind::Secret, 'taxapimouser_order_key', '', ['id' => 'taxapimouser_order_key', 'size' => 40, 'placeholder' => $order->isStored() ? __('stored — leave empty to keep it', 'taxapimouser') : '']), 'for' => 'taxapimouser_order_key', 'hint' => __('From My Mouser › APIs (Order API). Used only to put a purchase list into a new Mouser cart; nothing is ordered from here. Stored encrypted.', 'taxapimouser')],
                ...($order->isStored() ? [['label' => __('Delete the stored order key', 'taxapimouser'), 'control' => ListPage::field(InputKind::Flag, 'taxapimouser_order_forget')]] : []),
            ]);

        $query = isset($_GET['taxapimouser_test']) ? sanitize_text_field(wp_unslash((string) $_GET['taxapimouser_test'])) : '';
        $html .= '<h3>' . esc_html__('Test search', 'taxapimouser') . '</h3><p>' . ListPage::field(InputKind::Line, '', $query === '' ? 'BC547' : $query, ['id' => 'taxapimouser_test', 'placeholder' => 'BC547C']) . ' '
            . ListPage::button(__('Search', 'taxapimouser'), action: 'taxapimouser-test') . '</p>';
        // D-1661: the button's act is the page again with the part number (assets/test-search.js), not the settings form.
        wp_enqueue_script('taxapimouser-test-search', plugins_url('assets/test-search.js', dirname(__DIR__, 2) . '/wp-tax-api-mouser.php'), [], self::VERSION, true);

        if ($query === '' || $key->values() === null) {
            return $html;
        }

        if (! Transport::available()) {
            return $html . '<div class="notice notice-warning inline"><p>' . esc_html__('The Taxonomy Modeller has no call limits yet (D-1713); update it first.', 'taxapimouser') . '</p></div>';
        }

        try {
            $offers = (new MouserClient($key))->search($query);
        } catch (MouserApiError $e) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(self::message($e)) . '</p></div>';
        }

        $rows = [];

        foreach (array_slice($offers, 0, 5) as $offer) {
            $rows[] = [$offer['url'] === '' ? esc_html((string) $offer['number']) : \Taxmod\WordPress\Admin\Link::to((string) $offer['url'], (string) $offer['number']),
                esc_html(trim($offer['maker'] . ' ' . $offer['maker_number'])), esc_html((string) $offer['description']),
                esc_html((string) $offer['stock']), self::breaks($offer)];
        }

        // One table for every module's test search (D-1665): the shared grid, not a table of its own.
        return $html . \Taxmod\WordPress\Admin\Table::plain([[__('Mouser no.', 'taxapimouser')], [__('Maker', 'taxapimouser')], [__('Description', 'taxapimouser')],
            [__('In stock', 'taxapimouser')], [__('Price breaks', 'taxapimouser')]], $rows, __('Nothing found.', 'taxapimouser'));
    }

    /**
     * The modeller has checked capability and nonce (D-945); the key is sanitized here.
     *
     * @param array<string, mixed> $post already unslashed
     */
    private static function save(array $post): bool
    {
        // Stefan 12.12.: the order key is kept or deleted on its own; an empty field keeps what is stored.
        $order = self::orderKeys();
        $typed = is_string($post['taxapimouser_order_key'] ?? null) ? trim(sanitize_text_field($post['taxapimouser_order_key'])) : '';

        if (! $order->fromConstant()) {
            if (! empty($post['taxapimouser_order_forget'])) {
                $order->forget();
            } elseif ($typed !== '') {
                $order->save([$typed]);
            }
        }

        $key = self::keys();

        if ($key->fromConstant()) {
            return true;
        }

        if (! empty($post['taxapimouser_forget'])) {
            $key->forget();

            return true;
        }

        $key->save([is_string($post['taxapimouser_key'] ?? null) ? trim(sanitize_text_field($post['taxapimouser_key'])) : '']);

        return $key->values() !== null;
    }

    private static function message(MouserApiError $e): string
    {
        return match ($e->reason) {
            'no_key'      => __('No Mouser API key stored.', 'taxapimouser'),
            'empty_query' => __('Nothing to search for.', 'taxapimouser'),
            'busy'        => __('Too many calls just now; Mouser is left alone for a minute.', 'taxapimouser'),
            /* translators: %s: the calls allowed per day */
            'day_used'    => sprintf(__('The %s calls of today are used up; searches made before still show.', 'taxapimouser'), $e->detail),
            /* translators: %s: Mouser's message */
            'refused'     => sprintf(__('Mouser refused: %s', 'taxapimouser'), $e->detail),
            /* translators: %s: the transport error */
            default       => sprintf(__('Mouser not reachable: %s', 'taxapimouser'), $e->detail),
        };
    }

    /** The box «How to connect» beside the tab (D-963). */
    public static function guide(): string
    {
        return '<ol><li>' . esc_html__('Let Mouser send its order mails to the mailbox of Taxmod Mail (or forward them there).', 'taxapimouser') . '</li><li>'
            . esc_html__('Keep this module active: Taxmod Mail hands every Mouser mail to it, and the proposals appear in the Inbox.', 'taxapimouser') . '</li></ol><p>'
            . esc_html__('For the search: enter the API key from My Mouser › APIs under «API»; the purchasing page of Taxmod Stock then shows Mouser offers per position. Cart and order history follow.', 'taxapimouser') . '</p>';
    }

    /** The key, sealed in the modeller's vault (D-951), a constant in wp-config.php first (D-944). */
    public static function keys(): StoredSecrets
    {
        return new StoredSecrets(new StoredSecret('taxmod_mouser_key', 'mouser', 'TAXMOUSER_API_KEY'));
    }

    /** Stefan 12.12.: Mouser's second key (Order API), for the cart only. */
    public static function orderKeys(): StoredSecrets
    {
        return new StoredSecrets(new StoredSecret('taxmod_mouser_order_key', 'mouser', 'TAXMOUSER_ORDER_KEY'));
    }

    /**
     * The breaks as read, one per line in the site's notation (the modeller's shared {@see ListPage::breaks()}) — which one
     * applies the purchasing page decides for the quantity bought.
     *
     * @param array<string, mixed> $offer
     */
    private static function breaks(array $offer): string
    {
        return ListPage::breaks((array) ($offer['breaks'] ?? []), (string) ($offer['currency'] ?? ''));
    }
}
