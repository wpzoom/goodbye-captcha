<?php
/**
 * WPBruiser abilities for the WordPress Abilities API (WordPress 6.9+), so an AI
 * assistant connected through WPZOOM AI Connect or another MCP connector can read
 * what WPBruiser blocked, see which forms are protected and, when the site owner
 * allows it, turn a form's protection on or off.
 *
 * Nothing here exposes IP addresses, usernames, submitted content, license keys or
 * the token secret: the stats are counts per form, reason and day.
 *
 * @package WPBruiser
 */

defined( 'ABSPATH' ) || exit;

final class GdbcAbilities
{
	/**
	 * Whether AI assistants may change settings: '1' when on. Off until the site
	 * owner turns it on under WPBruiser > AI.
	 */
	CONST OPTION_WRITE_ACCESS = 'gdbc-ai-write-access';

	CONST CATEGORY = 'wpzoom';

	/**
	 * Hooks the registration. Called from the main plugin file.
	 */
	public static function init()
	{
		if(!function_exists('wp_register_ability'))
			return;

		add_action('wp_abilities_api_categories_init', array(__CLASS__, 'registerCategory'));
		add_action('wp_abilities_api_init', array(__CLASS__, 'registerAbilities'));
	}

	/**
	 * @return bool Whether AI assistants may change WPBruiser's settings.
	 */
	public static function isWriteAccessOn()
	{
		$value = GoodByeCaptcha::isNetworkActivated() ? get_site_option(self::OPTION_WRITE_ACCESS, '') : get_option(self::OPTION_WRITE_ACCESS, '');
		return '1' === (string)$value;
	}

	/**
	 * @param bool $isOn Whether AI assistants may change WPBruiser's settings.
	 */
	public static function setWriteAccess($isOn)
	{
		if(GoodByeCaptcha::isNetworkActivated())
			$isOn ? update_site_option(self::OPTION_WRITE_ACCESS, '1') : delete_site_option(self::OPTION_WRITE_ACCESS);
		else
			$isOn ? update_option(self::OPTION_WRITE_ACCESS, '1', false) : delete_option(self::OPTION_WRITE_ACCESS);
	}

	public static function deleteOptions()
	{
		delete_option(self::OPTION_WRITE_ACCESS);
		delete_site_option(self::OPTION_WRITE_ACCESS);
	}

	public static function registerCategory()
	{
		if(!function_exists('wp_register_ability_category') || wp_has_ability_category(self::CATEGORY))
			return;

		wp_register_ability_category(self::CATEGORY, array(
			'label'       => __('WPZOOM', 'goodbye-captcha'),
			'description' => __('Read and change the settings of WPZOOM themes and plugins.', 'goodbye-captcha'),
		));
	}

	/**
	 * @return bool Whether the current user can manage WPBruiser.
	 */
	public static function canManage()
	{
		return current_user_can(GdbcIntegrations::getRequiredCapability());
	}

	/**
	 * Permission for the write abilities: the capability, and write access turned on.
	 *
	 * @return bool|WP_Error
	 */
	public static function canChange()
	{
		if(!self::canManage())
			return false;

		if(!self::isWriteAccessOn())
		{
			return new WP_Error(
				'wpbruiser_ai_write_access_off',
				__('AI assistants can read WPBruiser\'s stats and settings, but not change them: write access is off. An administrator can turn it on under WPBruiser > AI.', 'goodbye-captcha')
			);
		}

		return true;
	}

	/**
	 * @param bool $isReadOnly  Whether the ability only reads.
	 * @param bool $isIdempotent Whether calling it twice has the same effect as once.
	 * @return array
	 */
	private static function getMeta($isReadOnly, $isIdempotent)
	{
		return array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'    => $isReadOnly,
				'destructive' => false,
				'idempotent'  => $isIdempotent,
			),
			'mcp'          => array('public' => true),
		);
	}

	public static function registerAbilities()
	{
		if(!function_exists('wp_register_ability'))
			return;

		$looseObject = array('type' => 'object', 'additionalProperties' => true);

		wp_register_ability('wpbruiser/get-blocked-attempts', array(
			'label'               => __('Get blocked attempts', 'goodbye-captcha'),
			'description'         => __('How many spam and bot submissions, login lockouts and other attacks WPBruiser blocked in the last N days (default 7): the total, the total for the period before, and counts by form, by reason and by day. Counts only: no IP addresses, usernames or submitted content.', 'goodbye-captcha'),
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'default'              => array(),
				'properties'           => array(
					'days' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => 365,
						'default'     => 7,
						'description' => __('Number of days to count back from now, 1 to 365.', 'goodbye-captcha'),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'logging'        => array('type' => 'boolean'),
					'log_days'       => array('type' => 'integer'),
					'days'           => array('type' => 'integer'),
					'from'           => array('type' => 'string'),
					'to'             => array('type' => 'string'),
					'total'          => array('type' => 'integer'),
					'previous_total' => array('type' => array('integer', 'null')),
					'by_form'        => array('type' => 'array', 'items' => $looseObject),
					'by_reason'      => array('type' => 'array', 'items' => $looseObject),
					'by_day'         => array('type' => 'array', 'items' => $looseObject),
					'note'           => array('type' => 'string'),
					'reports_url'    => array('type' => 'string'),
				),
				'additionalProperties' => true,
			),
			'execute_callback'    => array(__CLASS__, 'getBlockedAttempts'),
			'permission_callback' => array(__CLASS__, 'canManage'),
			'meta'                => self::getMeta(true, true),
		));

		wp_register_ability('wpbruiser/get-protection-settings', array(
			'label'               => __('Get protection settings', 'goodbye-captcha'),
			'description'         => __('Which forms WPBruiser protects: WordPress login, registration, lost password and comments, and every integration (form, shop and membership plugins) with its state and its forms switched on or off. Also lists the login, hardening and monitoring protections with whether each is on, and whether Test Mode is on. Use the module and form names with wpbruiser/set-form-protection.', 'goodbye-captcha'),
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'default'              => array(),
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'forms'        => array('type' => 'array', 'items' => $looseObject),
					'protections'  => array('type' => 'array', 'items' => $looseObject),
					'test_mode'    => array('type' => 'boolean'),
					'log_days'     => array('type' => 'integer'),
					'pro'          => $looseObject,
					'write_access' => array('type' => 'boolean'),
				),
				'additionalProperties' => true,
			),
			'execute_callback'    => array(__CLASS__, 'getProtectionSettings'),
			'permission_callback' => array(__CLASS__, 'canManage'),
			'meta'                => self::getMeta(true, true),
		));

		wp_register_ability('wpbruiser/get-checkup', array(
			'label'               => __('Get security checkup', 'goodbye-captcha'),
			'description'         => __('What WPBruiser\'s Checkup screen says needs attention: Test Mode left on, active plugins whose forms are not protected, updates waiting, closed or abandoned plugins, logging turned off.', 'goodbye-captcha'),
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'default'              => array(),
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'items'       => array('type' => 'array', 'items' => $looseObject),
					'checkup_url' => array('type' => 'string'),
				),
				'additionalProperties' => true,
			),
			'execute_callback'    => array(__CLASS__, 'getCheckup'),
			'permission_callback' => array(__CLASS__, 'canManage'),
			'meta'                => self::getMeta(true, true),
		));

		wp_register_ability('wpbruiser/set-form-protection', array(
			'label'               => __('Turn form protection on or off', 'goodbye-captcha'),
			'description'         => __('Turns WPBruiser\'s spam protection on or off for one form, or for every form of an integration. "module" is a module or integration name from wpbruiser/get-protection-settings (for example "WordPress", "WPZoomForms" or "WooCommerce"); "form" is one of its form names (for example "CommentsActivated") or a form label such as "Comments"; leave "form" out to switch all of the integration\'s forms. Needs write access, which the site owner turns on under WPBruiser > AI.', 'goodbye-captcha'),
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'module'  => array(
						'type'        => 'string',
						'description' => __('Module or integration name.', 'goodbye-captcha'),
					),
					'form'    => array(
						'type'        => 'string',
						'description' => __('Form name or label. Leave out for every form of the module.', 'goodbye-captcha'),
					),
					'enabled' => array(
						'type'        => 'boolean',
						'description' => __('true to turn protection on, false to turn it off.', 'goodbye-captcha'),
					),
				),
				'required'             => array('module', 'enabled'),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'module'  => array('type' => 'string'),
					'name'    => array('type' => 'string'),
					'changed' => array('type' => 'array', 'items' => array('type' => 'string')),
					'forms'   => array('type' => 'array', 'items' => $looseObject),
				),
				'additionalProperties' => true,
			),
			'execute_callback'    => array(__CLASS__, 'setFormProtection'),
			'permission_callback' => array(__CLASS__, 'canChange'),
			'meta'                => self::getMeta(false, true),
		));
	}

	/**
	 * @param array|null $input With days.
	 * @return array
	 */
	public static function getBlockedAttempts($input = null)
	{
		$days    = isset($input['days']) ? max(1, min(365, (int)$input['days'])) : 7;
		$logDays = (int)GdbcSettingsAdminModule::getInstance()->getOption(GdbcSettingsAdminModule::OPTION_MAX_LOGS_DAYS);
		$now     = time();
		$since   = $now - $days * DAY_IN_SECONDS;

		$arrResult = array(
			'logging'        => $logDays > 0,
			'log_days'       => $logDays,
			'days'           => $days,
			'from'           => gmdate('c', $since),
			'to'             => gmdate('c', $now),
			'total'          => 0,
			'previous_total' => null,
			'by_form'        => array(),
			'by_reason'      => array(),
			'by_day'         => array(),
			'note'           => '',
			'reports_url'    => GdbcSummaryReport::getAdminPageUrl('reports'),
		);

		if($logDays <= 0 || !GdbcDbAccessController::attemptsTableExists())
		{
			$arrResult['note'] = __('Blocked attempts are not being logged on this site, so there are no numbers. Logging can be turned on under WPBruiser > Settings.', 'goodbye-captcha');
			return $arrResult;
		}

		if($days > $logDays)
		{
			$arrResult['note'] = sprintf(
				/* translators: %d: number of days. */
				_n('Blocked attempts are kept for %d day, so older ones are not counted.', 'Blocked attempts are kept for %d days, so older ones are not counted.', $logDays, 'goodbye-captcha'),
				$logDays
			);
		}

		$arrResult['total'] = GdbcDbAccessController::countAttemptsSince($since);

		if($logDays >= 2 * $days)
			$arrResult['previous_total'] = GdbcDbAccessController::countAttemptsBetween($since - $days * DAY_IN_SECONDS, $since);

		$bruteForceModuleId = (int)GdbcModulesController::getModuleIdByName(GdbcModulesController::MODULE_BRUTE_FORCE);
		foreach((array)GdbcDbAccessController::getTopTargetedForms($since, 100) as $row)
		{
			$moduleId   = (int)$row->ModuleId;
			$moduleName = GdbcModulesController::getModuleNameById($moduleId);

			$arrResult['by_form'][] = array(
				'module' => null !== $moduleName ? (string)$moduleName : '',
				'label'  => $moduleId === $bruteForceModuleId ? __('Login lockouts', 'goodbye-captcha') : GdbcDashboardWidget::getFormLabel($moduleId, (int)$row->SectionId),
				'total'  => (int)$row->Total,
			);
		}

		$arrByReason = GdbcDbAccessController::countAttemptsByReasonSince($since);
		arsort($arrByReason);
		foreach($arrByReason as $reasonId => $total)
		{
			$arrResult['by_reason'][] = array(
				'reason' => GdbcRequestController::getRejectReasonDescription($reasonId),
				'total'  => (int)$total,
			);
		}

		foreach((array)GdbcDbAccessController::getCombinedAttemptsPerDay($days) as $row)
		{
			$arrResult['by_day'][] = array(
				'date'  => (string)$row->CreatedDate,
				'total' => (int)$row->AttemptsNumber,
			);
		}

		return $arrResult;
	}

	/**
	 * WordPress's own forms first, then every integration card.
	 *
	 * @return array[] Each with module, name, tier, state and forms.
	 */
	private static function getFormGroups()
	{
		$arrGroups = array();

		$arrGroups[] = array(
			'module' => GdbcModulesController::MODULE_WORDPRESS,
			'name'   => 'WordPress',
			'tier'   => GdbcIntegrations::TIER_FREE,
			'state'  => GdbcIntegrations::STATE_AVAILABLE,
			'forms'  => GdbcIntegrations::getForms(GdbcModulesController::MODULE_WORDPRESS),
		);

		foreach(GdbcIntegrations::getCards() as $arrCard)
		{
			$arrGroups[] = array(
				'module' => (string)$arrCard['Module'],
				'name'   => (string)$arrCard['Name'],
				'tier'   => (string)$arrCard['Tier'],
				'state'  => (string)$arrCard['State'],
				'forms'  => $arrCard['Forms'],
			);
		}

		return $arrGroups;
	}

	/**
	 * @param array[] $arrForms From GdbcIntegrations::getForms().
	 * @return array[]
	 */
	private static function describeForms(array $arrForms)
	{
		$arrDescribed = array();
		foreach($arrForms as $arrForm)
		{
			$arrDescribed[] = array(
				'form'    => (string)$arrForm['Option'],
				'label'   => (string)$arrForm['Label'],
				'enabled' => (bool)$arrForm['Enabled'],
				'opt_in'  => !empty($arrForm['OptIn']),
			);
		}

		return $arrDescribed;
	}

	/**
	 * @return array
	 */
	public static function getProtectionSettings()
	{
		$arrStateText = array(
			GdbcIntegrations::STATE_AVAILABLE     => __('Available: its forms can be switched on or off.', 'goodbye-captcha'),
			GdbcIntegrations::STATE_NOT_DETECTED  => __('Its plugin is not active on this site.', 'goodbye-captcha'),
			GdbcIntegrations::STATE_NEEDS_PRO     => __('Part of WPBruiser Pro, which is not active on this site.', 'goodbye-captcha'),
			GdbcIntegrations::STATE_NEEDS_LICENSE => __('Part of WPBruiser Pro, which is switched off until its license is active.', 'goodbye-captcha'),
		);

		$arrForms = array();
		foreach(self::getFormGroups() as $arrGroup)
		{
			$arrForms[] = array(
				'module'      => $arrGroup['module'],
				'name'        => $arrGroup['name'],
				'tier'        => $arrGroup['tier'],
				'state'       => $arrGroup['state'],
				'state_text'  => isset($arrStateText[$arrGroup['state']]) ? $arrStateText[$arrGroup['state']] : '',
				'forms'       => self::describeForms($arrGroup['forms']),
			);
		}

		$arrProtections = array();
		foreach(GdbcCheckupAdminPage::getProtections() as $groupKey => $arrGroup)
		{
			$arrItems = array();
			foreach((array)$arrGroup['Items'] as $arrItem)
			{
				$arrItems[] = array(
					'label'       => isset($arrItem['Label']) ? (string)$arrItem['Label'] : '',
					'description' => isset($arrItem['Why']) ? (string)$arrItem['Why'] : '',
					'on'          => isset($arrItem['IsOn']) ? (bool)$arrItem['IsOn'] : null,
					'recommended' => !empty($arrItem['IsRecommended']),
					'tier'        => isset($arrItem['Tier']) ? (string)$arrItem['Tier'] : GdbcIntegrations::TIER_FREE,
				);
			}

			$arrProtections[] = array(
				'group' => (string)$groupKey,
				'title' => isset($arrGroup['Title']) ? (string)$arrGroup['Title'] : '',
				'items' => $arrItems,
			);
		}

		// The license's state only, never its key or account links.
		$arrLicense = GdbcIntegrations::getProLicense();

		return array(
			'forms'        => $arrForms,
			'protections'  => $arrProtections,
			'test_mode'    => (bool)GdbcSettingsAdminModule::getInstance()->getOption(GdbcSettingsAdminModule::OPTION_TEST_MODE_ACTIVATED),
			'log_days'     => (int)GdbcSettingsAdminModule::getInstance()->getOption(GdbcSettingsAdminModule::OPTION_MAX_LOGS_DAYS),
			'pro'          => array(
				'active'   => null !== GdbcIntegrations::getProVersion(),
				'version'  => (string)GdbcIntegrations::getProVersion(),
				'features' => null !== $arrLicense ? (string)$arrLicense['features'] : '',
			),
			'write_access' => self::isWriteAccessOn(),
		);
	}

	/**
	 * @return array
	 */
	public static function getCheckup()
	{
		$isLogging = ((int)GdbcSettingsAdminModule::getInstance()->getOption(GdbcSettingsAdminModule::OPTION_MAX_LOGS_DAYS)) > 0;

		// Text and level only: the links can carry account details from WPBruiser Pro.
		$arrItems = array();
		foreach(GdbcSummaryReport::getChecks($isLogging, 'checkup') as $arrCheck)
		{
			$arrItems[] = array(
				'level' => isset($arrCheck['Level']) ? (string)$arrCheck['Level'] : 'notice',
				'text'  => isset($arrCheck['Text']) ? wp_strip_all_tags((string)$arrCheck['Text']) : '',
			);
		}

		return array(
			'items'       => $arrItems,
			'checkup_url' => GdbcSummaryReport::getAdminPageUrl('checkup'),
		);
	}

	/**
	 * Normalizes a name for loose matching: "Contact Form 7" and "contactform7" match.
	 *
	 * @param string $name
	 * @return string
	 */
	private static function normalizeName($name)
	{
		return strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string)$name));
	}

	/**
	 * @param array|null $input With module, form and enabled.
	 * @return array|WP_Error
	 */
	public static function setFormProtection($input = null)
	{
		$input      = is_array($input) ? $input : array();
		$moduleKey  = isset($input['module']) ? self::normalizeName($input['module']) : '';
		$formKey    = isset($input['form']) ? self::normalizeName($input['form']) : '';
		$isEnabled  = !empty($input['enabled']);

		$arrGroup = null;
		foreach(self::getFormGroups() as $arrCandidate)
		{
			if($moduleKey === self::normalizeName($arrCandidate['module']) || $moduleKey === self::normalizeName($arrCandidate['name']))
			{
				$arrGroup = $arrCandidate;
				break;
			}
		}

		if('' === $moduleKey || null === $arrGroup)
			return new WP_Error('wpbruiser_unknown_module', __('WPBruiser has no module or integration by that name. Get the names with wpbruiser/get-protection-settings.', 'goodbye-captcha'));

		if(GdbcIntegrations::STATE_AVAILABLE !== $arrGroup['state'] || empty($arrGroup['forms']))
		{
			$arrMessages = array(
				/* translators: %s: integration name, such as "WooCommerce". */
				GdbcIntegrations::STATE_NOT_DETECTED  => __('%s is not active on this site, so there is nothing to protect.', 'goodbye-captcha'),
				/* translators: %s: integration name, such as "WooCommerce". */
				GdbcIntegrations::STATE_NEEDS_PRO     => __('%s protection is part of WPBruiser Pro, which is not active on this site.', 'goodbye-captcha'),
				/* translators: %s: integration name, such as "WooCommerce". */
				GdbcIntegrations::STATE_NEEDS_LICENSE => __('%s protection is part of WPBruiser Pro, which is switched off until its license is active.', 'goodbye-captcha'),
			);
			$message = isset($arrMessages[$arrGroup['state']]) ? $arrMessages[$arrGroup['state']] : $arrMessages[GdbcIntegrations::STATE_NOT_DETECTED];

			return new WP_Error('wpbruiser_integration_unavailable', sprintf($message, $arrGroup['name']));
		}

		$arrOptionNames = array();
		if('' !== $formKey)
		{
			foreach($arrGroup['forms'] as $arrForm)
			{
				if($formKey === self::normalizeName($arrForm['Option']) || $formKey === self::normalizeName($arrForm['Label']))
				{
					$arrOptionNames[] = $arrForm['Option'];
					break;
				}
			}

			if(empty($arrOptionNames))
			{
				return new WP_Error('wpbruiser_unknown_form', sprintf(
					/* translators: 1: integration name, 2: list of form names. */
					__('%1$s has no form by that name. Its forms are: %2$s.', 'goodbye-captcha'),
					$arrGroup['name'],
					implode(', ', wp_list_pluck($arrGroup['forms'], 'Label'))
				));
			}
		}
		else
		{
			// Like the card's main switch: turning on leaves opt-in forms alone.
			foreach($arrGroup['forms'] as $arrForm)
			{
				if(!$isEnabled || empty($arrForm['OptIn']))
					$arrOptionNames[] = $arrForm['Option'];
			}
		}

		$adminModuleInstance = GdbcModulesController::getAdminModuleInstance($arrGroup['module']);
		if(null === $adminModuleInstance)
			return new WP_Error('wpbruiser_unknown_module', __('WPBruiser has no module or integration by that name. Get the names with wpbruiser/get-protection-settings.', 'goodbye-captcha'));

		foreach($arrOptionNames as $optionName)
		{
			if($isEnabled)
				$adminModuleInstance->saveOption($optionName, 1);
			else
				$adminModuleInstance->deleteOption($optionName, GoodByeCaptcha::isNetworkActivated());
		}

		return array(
			'module'  => $arrGroup['module'],
			'name'    => $arrGroup['name'],
			'changed' => array_values($arrOptionNames),
			'forms'   => self::describeForms(GdbcIntegrations::getForms($arrGroup['module'])),
		);
	}

	private function __construct() {}
}
