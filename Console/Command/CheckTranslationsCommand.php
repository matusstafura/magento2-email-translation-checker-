<?php
declare(strict_types=1);

namespace MatusStafura\EmailTranslationChecker\Console\Command;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\App\TemplateTypesInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Framework\View\Design\ThemeInterface;
use Magento\Email\Model\Template\Config as EmailTemplateConfig;
use Magento\Email\Model\TemplateFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\Address\Renderer as OrderAddressRenderer;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * DEVELOPMENT TOOL — NOT FOR PRODUCTION USE.
 * See README.md for full usage. Quick reference:
 *
 *   bin/magento email:check-translations --list
 *   bin/magento email:check-translations --list-themes
 *   bin/magento email:check-translations --store=3 --email=order_new
 *   bin/magento email:check-translations --store=3 --email=order_new --order-id=123456
 *   bin/magento email:check-translations --store=3 --email=order_new --theme=Vendor/theme_code
 *   bin/magento email:check-translations --store=3 --email=order_new --file=/absolute/path/order_new.html
 *   bin/magento email:check-translations --store=3 --email=order_new -v   (verbose diagnostics)
 *
 * NOTE: the config paths in EMAIL_GROUPS are the standard Magento 2.4.7 defaults from
 * module-sales/etc/config.xml, module-customer/etc/config.xml and module-newsletter/etc/config.xml.
 * Third-party modules or version drift can shift a key name — sanity-check with:
 *   bin/magento config:show <path> --scope=stores --scope-code=<store_code>
 */
class CheckTranslationsCommand extends Command
{
    private const OPT_STORE = 'store';
    private const OPT_EMAIL = 'email';
    private const OPT_LIST = 'list';
    private const OPT_ORDER_ID = 'order-id';
    private const OPT_THEME = 'theme';
    private const OPT_LIST_THEMES = 'list-themes';
    private const OPT_FILE = 'file';

    /** code => [label, config path, variable set type] */
    private const EMAIL_GROUPS = [
        'order_new' => ['New Order (Customer)', 'sales_email/order/template', 'order'],
        'order_new_guest' => ['New Order (Guest)', 'sales_email/order/guest_template', 'order'],
        'order_update' => ['Order Update (Customer)', 'sales_email/order_comment/template', 'order'],
        'order_update_guest' => ['Order Update (Guest)', 'sales_email/order_comment/guest_template', 'order'],
        'invoice_new' => ['New Invoice (Customer)', 'sales_email/invoice/template', 'order'],
        'invoice_new_guest' => ['New Invoice (Guest)', 'sales_email/invoice/guest_template', 'order'],
        'invoice_update' => ['Invoice Update (Customer)', 'sales_email/invoice_comment/template', 'order'],
        'invoice_update_guest' => ['Invoice Update (Guest)', 'sales_email/invoice_comment/guest_template', 'order'],
        'shipment_new' => ['New Shipment (Customer)', 'sales_email/shipment/template', 'order'],
        'shipment_new_guest' => ['New Shipment (Guest)', 'sales_email/shipment/guest_template', 'order'],
        'shipment_update' => ['Shipment Update (Customer)', 'sales_email/shipment_comment/template', 'order'],
        'shipment_update_guest' => ['Shipment Update (Guest)', 'sales_email/shipment_comment/guest_template', 'order'],
        'creditmemo_new' => ['New Credit Memo (Customer)', 'sales_email/creditmemo/template', 'order'],
        'creditmemo_new_guest' => ['New Credit Memo (Guest)', 'sales_email/creditmemo/guest_template', 'order'],
        'creditmemo_update' => ['Credit Memo Update (Customer)', 'sales_email/creditmemo_comment/template', 'order'],
        'creditmemo_update_guest' => ['Credit Memo Update (Guest)', 'sales_email/creditmemo_comment/guest_template', 'order'],
        'password_forgot' => ['Forgot Password', 'customer/password/forgot_email_template', 'customer'],
        'password_reset' => ['Reset Password Confirmation', 'customer/password/reset_password_template', 'customer'],
        'account_new' => ['New Account (with password)', 'customer/create_account/email_template', 'customer'],
        'account_new_nopassword' => ['New Account (no password)', 'customer/create_account/email_no_password_template', 'customer'],
        'account_confirm' => ['Account Confirmation Needed', 'customer/create_account/email_confirmation_template', 'customer'],
        'account_confirmed' => ['Account Confirmed', 'customer/create_account/email_confirmed_template', 'customer'],
        'newsletter_confirm' => ['Newsletter Subscription Confirm', 'newsletter/subscription/confirm_email_template', 'none'],
        'newsletter_success' => ['Newsletter Subscription Success', 'newsletter/subscription/success_email_template', 'none'],
        'newsletter_unsubscribe' => ['Newsletter Unsubscribe', 'newsletter/subscription/un_email_template', 'none'],
    ];

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly TemplateFactory $templateFactory,
        private readonly EmailTemplateConfig $emailTemplateConfig,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly DirectoryList $directoryList,
        private readonly State $appState,
        private readonly OrderAddressRenderer $addressRenderer,
        private readonly ThemeProviderInterface $themeProvider,
        private readonly ResourceConnection $resourceConnection,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('email:check-translations')
            ->setDescription('[DEV ONLY] Resolve and render a transactional email for a given store, for manual translation review.')
            ->addOption(self::OPT_LIST, null, InputOption::VALUE_NONE, 'List all known email codes')
            ->addOption(self::OPT_STORE, null, InputOption::VALUE_REQUIRED, 'Store ID to check')
            ->addOption(self::OPT_EMAIL, null, InputOption::VALUE_REQUIRED, 'Email code to check (see --list)')
            ->addOption(
                self::OPT_ORDER_ID,
                null,
                InputOption::VALUE_REQUIRED,
                'Real order entity_id to use as sample data (optional; latest order in the store is auto-picked if omitted)'
            )
            ->addOption(
                self::OPT_THEME,
                null,
                InputOption::VALUE_REQUIRED,
                'Force a specific theme_path (see --list-themes) instead of the store\'s configured theme'
            )
            ->addOption(self::OPT_LIST_THEMES, null, InputOption::VALUE_NONE, 'List all registered frontend theme full paths (exact strings to use with --theme)')
            ->addOption(
                self::OPT_FILE,
                null,
                InputOption::VALUE_REQUIRED,
                'Bypass theme resolution entirely and render this exact .html file (absolute path, or relative to Magento root)'
            );
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<comment>⚠ Development tool — not intended for production use.</comment>');

        if ($input->getOption(self::OPT_LIST)) {
            return $this->printList($output);
        }

        if ($input->getOption(self::OPT_LIST_THEMES)) {
            return $this->printThemes($output);
        }

        try {
            $this->appState->setAreaCode(Area::AREA_FRONTEND);
        } catch (LocalizedException $e) {
            // Area code already set (e.g. re-entrant call) — safe to ignore.
        }

        $storeIdRaw = $input->getOption(self::OPT_STORE);
        $emailCode = $input->getOption(self::OPT_EMAIL);

        if ($storeIdRaw === null || $emailCode === null) {
            $output->writeln('<error>Both --store and --email are required (or use --list to see email codes).</error>');
            return 1;
        }

        if (!isset(self::EMAIL_GROUPS[$emailCode])) {
            $output->writeln("<error>Unknown email code '{$emailCode}'. Run with --list to see valid codes.</error>");
            return 1;
        }

        [$label, $configPath, $varType] = self::EMAIL_GROUPS[$emailCode];
        $storeId = (int) $storeIdRaw;

        try {
            $store = $this->storeManager->getStore($storeId);
        } catch (\Exception $e) {
            $output->writeln("<error>Invalid store id {$storeId}: {$e->getMessage()}</error>");
            return 1;
        }

        $templateId = $this->scopeConfig->getValue($configPath, ScopeInterface::SCOPE_STORE, $storeId);
        $locale = $this->scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId);

        $output->writeln("<info>Store:</info> {$store->getCode()} (id={$storeId}, locale={$locale})");
        $output->writeln("<info>Email:</info> {$label} ({$emailCode})");

        if ($output->isVerbose()) {
            $output->writeln("<info>Config path:</info> {$configPath}");
        }

        if ($templateId === null || $templateId === '') {
            $output->writeln('<error>No template resolved at all for this store/path — check the config path is correct for your Magento version.</error>');
            return 1;
        }

        $isCustom = is_numeric($templateId);
        if ($output->isVerbose()) {
            $output->writeln('<info>Resolved type:</info> ' . ($isCustom
                ? "custom (template_id={$templateId})"
                : "system default ('{$templateId}')"));
        }

        $template = $this->templateFactory->create();
        $fileOverride = $input->getOption(self::OPT_FILE);

        if ($fileOverride) {
            $filePath = $this->resolveFilePath($fileOverride);
            if (!is_file($filePath)) {
                $output->writeln("<error>File not found: {$filePath}</error>");
                return 1;
            }
            $output->writeln("<info>Forced file:</info> {$filePath}");

            $raw = file_get_contents($filePath);
            $subject = '';
            if (preg_match('/<!--@subject\s+(.*?)\s*@-->/s', $raw, $m)) {
                $subject = $m[1];
            } else {
                $output->writeln('<comment>No @subject comment found in file — subject will be blank.</comment>');
            }
            $body = $this->stripLeadingComments($raw);

            $template->setDesignConfig(['area' => Area::AREA_FRONTEND, 'store' => $storeId]);
            $template->setData('template_type', TemplateTypesInterface::TYPE_HTML);
            $template->setData('template_subject', $subject);
            $template->setData('template_text', $body);
        } else {
            $themeOverride = $input->getOption(self::OPT_THEME);
            $themeModel = null;
            $designConfig = ['area' => Area::AREA_FRONTEND, 'store' => $storeId];

            if ($themeOverride) {
                $themeModel = $this->themeProvider->getThemeByFullPath('frontend/' . $themeOverride);
                if ($themeModel === null || !$themeModel->getId()) {
                    $output->writeln("<error>Theme '{$themeOverride}' is not a registered theme (checked full path 'frontend/{$themeOverride}').</error>");
                    $output->writeln('<comment>Run with --list-themes to see the exact registered paths.</comment>');
                    return 1;
                }
                $designConfig['theme'] = $themeModel;
                $output->writeln("<comment>Forcing theme override:</comment> {$themeOverride} (theme_id={$themeModel->getId()})");
            }
            $template->setDesignConfig($designConfig);

            if ($isCustom) {
                $template->load((int) $templateId);
            } else {
                // Loads the XML-configured default template (module/theme view/frontend/email/*.html),
                // same mechanism as Admin > System > Config > "Load default template".
                $designParams = $template->getDesignParams();

                if ($output->isVerbose()) {
                    $chainStartTheme = $themeModel;
                    if ($chainStartTheme === null && !empty($designParams['theme'])) {
                        $chainStartTheme = $designParams['theme'] instanceof ThemeInterface
                            ? $designParams['theme']
                            : $this->themeProvider->getThemeByFullPath('frontend/' . $designParams['theme']);
                    }
                    $this->printThemeChain($output, $chainStartTheme);

                    try {
                        $resolvedFile = $this->emailTemplateConfig->getTemplateFilename($templateId, $designParams);
                        $output->writeln("<info>Resolved file:</info> {$resolvedFile}");
                        $output->writeln('<info>File exists:</info> ' . (is_file($resolvedFile) ? 'yes' : 'NO — falling further down the chain or missing entirely'));
                    } catch (\Throwable $e) {
                        $output->writeln("<comment>Could not resolve exact file path: {$e->getMessage()}</comment>");
                    }
                    $output->writeln('<comment>Tip: if this ever disagrees with reality, use --file=/path/to/template.html to bypass resolution entirely.</comment>');
                }
                $template->loadDefault($templateId);
            }
        }

        $variables = $this->buildVariables($varType, $storeId, $input, $output);

        try {
            $subject = $template->getProcessedTemplateSubject($variables);
            $body = $template->getProcessedTemplate($variables);
        } catch (\Throwable $e) {
            $output->writeln("<error>Rendering failed: {$e->getMessage()}</error>");
            $output->writeln('<comment>Tip: retry with --order-id pointing at a real order in this store, so {{var}} directives have real data to resolve against instead of blanks.</comment>');
            return 1;
        }

        $output->writeln('');
        $output->writeln('<info>--- Subject ---</info>');
        $output->writeln($subject);
        $output->writeln('');
        $output->writeln('<info>--- Body (plain text) ---</info>');
        $output->writeln($this->toPlainText($body));

        $filePath = $this->saveHtml($storeId, $emailCode, $body);
        $output->writeln('');
        $output->writeln("<info>Full HTML saved to:</info> {$filePath}");

        return 0;
    }

    private function resolveFilePath(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }
        return rtrim($this->directoryList->getRoot(), '/') . '/' . ltrim($path, '/');
    }

    private function stripLeadingComments(string $html): string
    {
        $html = ltrim($html);
        while (preg_match('/^<!--.*?-->/s', $html, $m)) {
            $html = ltrim(substr($html, strlen($m[0])));
        }
        return $html;
    }

    private function printThemes(OutputInterface $output): int
    {
        $connection = $this->resourceConnection->getConnection();
        $tableName = $this->resourceConnection->getTableName('theme');
        $select = $connection->select()
            ->from($tableName, ['theme_id', 'area', 'theme_path', 'code', 'parent_id'])
            ->where('area = ?', 'frontend')
            ->order('theme_path ASC');
        $rows = $connection->fetchAll($select);

        $table = new Table($output);
        $table->setHeaders(['theme_id', 'theme_path (use this with --theme)', 'code', 'parent_id']);
        foreach ($rows as $row) {
            $table->addRow([$row['theme_id'], $row['theme_path'], $row['code'], $row['parent_id'] ?? '(none)']);
        }
        $table->render();
        $output->writeln('<comment>Note: --theme expects theme_path exactly as shown above.</comment>');
        return 0;
    }

    private function printThemeChain(OutputInterface $output, ?ThemeInterface $theme): void
    {
        if ($theme === null) {
            $output->writeln('<comment>Could not resolve a theme object to walk — Magento may still fall back internally, but this tool can\'t show you the chain. Try passing --theme explicitly (see --list-themes).</comment>');
            return;
        }

        $chain = [];
        $current = $theme;
        $guard = 0;

        while ($current !== null && $guard < 10) {
            $chain[] = $current->getCode() . " (theme_id={$current->getId()})";
            $current = $current->getParentTheme();
            $guard++;
        }
        $chain[] = '(module base — vendor/magento/module-*/view/frontend/email)';

        $output->writeln('<info>Theme fallback chain:</info> ' . implode(' → ', $chain));
    }

    private function printList(OutputInterface $output): int
    {
        $table = new Table($output);
        $table->setHeaders(['Code', 'Label', 'Config Path']);
        foreach (self::EMAIL_GROUPS as $code => [$label, $path]) {
            $table->addRow([$code, $label, $path]);
        }
        $table->render();
        return 0;
    }

    private function buildVariables(string $varType, int $storeId, InputInterface $input, OutputInterface $output): array
    {
        $variables = [
            'store' => $this->storeManager->getStore($storeId),
        ];

        if ($varType === 'order') {
            $order = $this->resolveOrder($storeId, $input, $output);
            if ($order !== null) {
                $variables['order'] = $order;
                $variables['order_id'] = $order->getEntityId();
                $variables['billing'] = $order->getBillingAddress() ?: new DataObject();
                $variables['payment_html'] = '';
                $variables['comment'] = '';
                $variables['created_at_formatted'] = $order->getCreatedAtFormatted(2);

                // Mirrors Magento\Sales\Model\Order\Email\Sender\*::prepareTemplate() —
                // several templates read customer_name etc. from 'order_data', not from 'order' directly.
                $variables['order_data'] = [
                    'customer_name' => $order->getCustomerName(),
                    'is_not_virtual' => (int) !$order->getIsVirtual(),
                    'email_customer_note' => $order->getEmailCustomerNote() ?: '',
                    'frontend_status_label' => $order->getFrontendStatusLabel(),
                ];

                try {
                    $variables['formattedBillingAddress'] = $order->getBillingAddress()
                        ? $this->addressRenderer->format($order->getBillingAddress(), 'html')
                        : '';
                    $variables['formattedShippingAddress'] = (!$order->getIsVirtual() && $order->getShippingAddress())
                        ? $this->addressRenderer->format($order->getShippingAddress(), 'html')
                        : '';
                } catch (\Throwable $e) {
                    // Address renderer can be picky about incomplete region/country data on odd test orders.
                    $variables['formattedBillingAddress'] = $variables['formattedBillingAddress'] ?? '';
                    $variables['formattedShippingAddress'] = $variables['formattedShippingAddress'] ?? '';
                    $output->writeln("<comment>Could not format address block: {$e->getMessage()}</comment>");
                }

                if ($output->isVerbose()) {
                    $output->writeln('<comment>order_data debug:</comment> ' . json_encode($variables['order_data']));
                    $output->writeln("<comment>order.state / order.status raw:</comment> {$order->getState()} / {$order->getStatus()}");
                }
            } else {
                $output->writeln('<comment>No order found for this store — rendering with blank order data. Pass --order-id to use a real one.</comment>');
                $variables['order'] = new DataObject();
                $variables['billing'] = new DataObject();
                $variables['order_data'] = ['customer_name' => '', 'is_not_virtual' => 1, 'email_customer_note' => ''];
            }
        } elseif ($varType === 'customer') {
            $variables['customer'] = new DataObject(['name' => 'Test Customer', 'email' => 'test@example.com']);
            $variables['customer_name'] = 'Test Customer';
            $variables['reset_store_url'] = 'https://example.com/reset';
            $variables['back_url'] = 'https://example.com';
        }

        return $variables;
    }

    private function resolveOrder(int $storeId, InputInterface $input, OutputInterface $output): ?OrderInterface
    {
        $orderId = $input->getOption(self::OPT_ORDER_ID);
        if ($orderId !== null) {
            try {
                return $this->orderRepository->get((int) $orderId);
            } catch (\Exception $e) {
                $output->writeln("<error>Could not load order {$orderId}: {$e->getMessage()}</error>");
                return null;
            }
        }

        // Auto-pick the most recently placed order in this store as sample data.
        $criteria = $this->searchCriteriaBuilder
            ->addFilter('store_id', $storeId)
            ->addSortOrder((new SortOrder())->setField('created_at')->setDirection(SortOrder::SORT_DESC))
            ->setPageSize(1)
            ->create();

        $items = $this->orderRepository->getList($criteria)->getItems();
        return $items ? reset($items) : null;
    }

    private function toPlainText(string $html): string
    {
        $text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $html) ?? $html;
        $text = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $text) ?? $text;
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<\/(p|div|tr|li|h[1-6])>/i', "\n", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\n\s*\n+/', "\n\n", $text) ?? $text;
        return trim($text);
    }

    private function saveHtml(int $storeId, string $emailCode, string $html): string
    {
        $dir = $this->directoryList->getPath(DirectoryList::VAR_DIR) . '/email-translation-checker';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . "/store{$storeId}_{$emailCode}.html";
        file_put_contents($path, $html);
        return $path;
    }
}
