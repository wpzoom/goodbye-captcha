<?php
/**
 * The AI screen: what an AI assistant connected through WPZOOM AI Connect can do
 * with WPBruiser, the button that sets AI Connect up, and the switch that lets
 * assistants change settings.
 *
 * @package WPBruiser
 */

defined( 'ABSPATH' ) || exit;

class GdbcAiAdminPage extends GdbcBaseAdminPage
{
	CONST NONCE_ACTION = 'gdbc-ai-settings';
	CONST SAVED_ARG    = 'gdbc-ai-saved';

	/**
	 * Where the install is recorded as coming from, in AI Connect.
	 */
	CONST AI_CONNECT_SOURCE = 'goodbye-captcha';

	CONST AI_CONNECT_URL = 'https://www.wpzoom.com/plugins/ai-connect/';

	public function __construct($pageMenuTitle, $pageBrowserTitle, $pluginSlug)
	{
		parent::__construct($pageMenuTitle, $pageBrowserTitle, $pluginSlug);

		add_action(GoodByeCaptcha::isNetworkActivated() ? 'network_admin_notices' : 'admin_notices', array($this, 'renderSavedNotice'));
	}

	/**
	 * The screen has no module settings, but is always shown.
	 *
	 * @return bool
	 */
	public function hasRegisteredModules()
	{
		return true;
	}

	public function registerPageMetaBoxes()
	{
		parent::registerPageMetaBoxes();

		add_meta_box(
			'gdbc-ai-metabox',
			__('WPZOOM AI Connect', 'goodbye-captcha'),
			array($this, 'renderAiMetaBox'),
			$this->getAdminScreenId(),
			'advanced',
			'core',
			null
		);
	}

	/**
	 * Labels for the shared AI Connect button, in this plugin's text domain.
	 *
	 * @return string[]
	 */
	public static function getAiConnectLabels()
	{
		return array(
			'install'           => __('Install AI Connect', 'goodbye-captcha'),
			'activate'          => __('Activate AI Connect', 'goodbye-captcha'),
			'open'              => __('Connect your AI', 'goodbye-captcha'),
			'installing'        => __('Installing AI Connect…', 'goodbye-captcha'),
			'activating'        => __('Activating…', 'goodbye-captcha'),
			'done'              => __('Done. Opening AI Connect…', 'goodbye-captcha'),
			'failed'            => __('That did not work:', 'goodbye-captcha'),
			'fallback'          => __('Install it from WordPress instead', 'goodbye-captcha'),
			'error_unsupported' => __('WPZOOM AI Connect needs WordPress 6.9 or newer.', 'goodbye-captcha'),
			'error_install'     => __('You are not allowed to install plugins on this site.', 'goodbye-captcha'),
			'error_activate'    => __('You are not allowed to activate plugins on this site.', 'goodbye-captcha'),
			'error_files'       => __('WordPress could not write the plugin files here.', 'goodbye-captcha'),
		);
	}

	/**
	 * Whether this WordPress has the Abilities API that AI Connect needs.
	 *
	 * @return bool
	 */
	private static function isSupported()
	{
		if(class_exists('WPZOOM_AI_Connect_Installer'))
			return 'unsupported' !== WPZOOM_AI_Connect_Installer::state();

		return function_exists('wp_register_ability');
	}

	public function renderAiMetaBox()
	{
		$isSupported = self::isSupported();
		?>
		<div class="gdbc-ai">
			<p class="gdbc-ai__intro"><?php esc_html_e('Connect Claude or ChatGPT to this site with the free WPZOOM AI Connect plugin, then ask about WPBruiser in plain words. It asks you before it changes anything.', 'goodbye-captcha'); ?></p>

			<?php if(!$isSupported) : ?>

				<p><?php esc_html_e('AI features need WordPress 6.9 or newer.', 'goodbye-captcha'); ?></p>

			<?php else : ?>

				<h3 class="gdbc-ai__title"><?php esc_html_e('Things you can ask', 'goodbye-captcha'); ?></h3>
				<ul class="gdbc-ai__prompts">
					<li><?php esc_html_e('How many spam attempts did WPBruiser block this week, and which forms did bots go for?', 'goodbye-captcha'); ?></li>
					<li><?php esc_html_e('Which of my forms are not protected by WPBruiser yet?', 'goodbye-captcha'); ?></li>
					<li><?php esc_html_e('Turn on WPBruiser protection for the comment form.', 'goodbye-captcha'); ?></li>
				</ul>

				<?php if(class_exists('WPZOOM_AI_Connect_Installer') && WPZOOM_AI_Connect_Installer::can_act()) : ?>
					<p class="gdbc-ai__connect">
						<?php
						WPZOOM_AI_Connect_Installer::button(array(
							'source' => self::AI_CONNECT_SOURCE,
							'class'  => 'button button-primary',
							'labels' => self::getAiConnectLabels(),
						));
						?>
					</p>
				<?php endif; ?>

				<form method="post" action="">
					<?php wp_nonce_field(self::NONCE_ACTION); ?>
					<input type="hidden" name="gdbc_ai_save" value="1" />
					<table class="form-table" role="presentation">
						<tbody>
							<tr>
								<th scope="row"><label for="gdbc-ai-write-access"><?php esc_html_e('Let AI Change Settings', 'goodbye-captcha'); ?></label></th>
								<td>
									<input type="checkbox" id="gdbc-ai-write-access" name="gdbc_ai_write_access" value="1" <?php checked(GdbcAbilities::isWriteAccessOn()); ?> />
									<p class="description"><?php esc_html_e('Lets AI assistants turn protection on or off for your forms. Reading blocked attempts and settings works without it.', 'goodbye-captcha'); ?></p>
								</td>
							</tr>
						</tbody>
					</table>
					<?php submit_button(); ?>
				</form>

			<?php endif; ?>

			<p class="gdbc-ai__more">
				<a href="<?php echo esc_url(self::AI_CONNECT_URL); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Learn more', 'goodbye-captcha'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'goodbye-captcha'); ?></span></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Saves the "Let AI Change Settings" switch. Runs on admin_init.
	 */
	public static function handleSaveRequest()
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked below.
		if(empty($_POST['gdbc_ai_save']))
			return;

		if(!current_user_can(GdbcIntegrations::getRequiredCapability()))
			return;

		check_admin_referer(self::NONCE_ACTION);

		GdbcAbilities::setWriteAccess(!empty($_POST['gdbc_ai_write_access']));

		$redirectUrl = wp_get_referer() ? wp_get_referer() : GdbcSummaryReport::getAdminPageUrl('ai');
		wp_safe_redirect(add_query_arg(self::SAVED_ARG, '1', remove_query_arg(self::SAVED_ARG, $redirectUrl)));
		exit;
	}

	public function renderSavedNotice()
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks whether to show the message.
		if(empty($_GET[self::SAVED_ARG]) || !$this->isActive())
			return;

		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved.', 'goodbye-captcha') . '</p></div>';
	}
}
