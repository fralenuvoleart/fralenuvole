<?php

/**
 * PBS module constants
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Constants
 */
const PBS_PREFIX = 'pbs';

const PBS_JS_REMOVE_HTML_SELECTOR = '.section-services .wp-block-post-title a';

const PBS_JS_REMOVE_HTML_STRINGS = array(
	'en' => ' in Georgia',
	'ru' => ' В Грузии',
	'ar' => 'في جورجيا ',
	'zh' => '格鲁吉亚公',
);

// M7 Treated EN blog allowlist (25 posts). Empty array [] rolls out to all eligible posts.
const PBS_POST_CTA_TARGET_IDS = array(
	43297,
	22003,
	13153,
	39709,
	43084,
	5480,
	10465,
	42816,
	42570,
	19585,
	43099,
	11354,
	15572,
	43014,
	43285,
	39681,
	43633,
	42949,
	5630,
	44331,
	40306,
	43923,
	44584,
	48905,
	15737,
);

const PBS_POST_CTA_CATEGORY_MAP = array(
	'bank-account'         => 'bank_account',
	'company-registration' => 'company',
	'visa-residency'       => 'residency',
	'law-taxes'            => 'tax_legal',
	'real-estate'          => 'real_estate',
	'licensing'            => 'crypto_lic',
	'finance-investment'   => 'bank_account',
);

const PBS_POST_CTA_EXCLUDED_CATEGORIES = array(
	'life-georgia',
	'gruziya-detalyah',
	'life-georgia-ar',
	'life-georgia-zh',
);

const PBS_POST_CTA_CLUSTERS = array(
	'bank_account' => array(
		'title'     => 'Need a Georgian bank account opened remotely?',
		'text'      => 'Our Tbilisi legal team handles KYC pre-checks, PoA filings, and Bank of Georgia / TBC onboarding end to end.',
		'btn_label' => 'Explore Bank Account Service',
		'btn_url'   => 'bank-account-georgia',
		'links'     => array(
			array(
				'label' => 'Corporate Banking',
				'url'   => 'corporate-bank-account-georgia',
			),
			array(
				'label' => 'Individual Entrepreneur (1% Tax)',
				'url'   => 'individual-entrepreneur-georgia',
			),
		),
	),
	'ie'           => array(
		'title'     => 'Register your 1% Small Business Status in Georgia',
		'text'      => 'Complete remote IE registration, tax-portal activation, and monthly 1% filing compliance without flying to Tbilisi.',
		'btn_label' => 'Explore IE Registration Service',
		'btn_url'   => 'individual-entrepreneur-georgia',
		'links'     => array(
			array(
				'label' => 'Open a Bank Account',
				'url'   => 'bank-account-georgia',
			),
			array(
				'label' => 'Residence Permit',
				'url'   => 'visa-residency-georgia',
			),
		),
	),
	'company'      => array(
		'title'     => 'Ready to register your company in Georgia?',
		'text'      => 'Remote LLC, Virtual Zone, or Free Zone setup with Public Registry filing, legal address, and corporate bank support.',
		'btn_label' => 'Explore Company Registration',
		'btn_url'   => 'company-registration-georgia',
		'links'     => array(
			array(
				'label' => 'Corporate Bank Account',
				'url'   => 'corporate-bank-account-georgia',
			),
			array(
				'label' => 'Accounting Services',
				'url'   => 'accounting-services-georgia',
			),
		),
	),
	'residency'    => array(
		'title'     => 'Applying for a Georgian residence permit?',
		'text'      => 'Our immigration lawyers prepare your application, translations, and Public Service Hall filing to avoid preventable refusals.',
		'btn_label' => 'Explore Visa & Residency Service',
		'btn_url'   => 'visa-residency-georgia',
		'links'     => array(
			array(
				'label' => 'Work Permit 2026',
				'url'   => 'work-permit-georgia',
			),
			array(
				'label' => 'Tax Residency',
				'url'   => 'tax-residency-georgia',
			),
		),
	),
	'work_permit'  => array(
		'title'     => 'Prepare for Georgia’s 2026 work permit rules',
		'text'      => 'Get compliant work-permit structuring and residency filing tailored to founders, remote employees, and IE holders.',
		'btn_label' => 'Explore Work Permit Service',
		'btn_url'   => 'work-permit-georgia',
		'links'     => array(
			array(
				'label' => 'Residence Permits',
				'url'   => 'visa-residency-georgia',
			),
			array(
				'label' => 'Company Registration',
				'url'   => 'company-registration-georgia',
			),
		),
	),
	'tax_legal'    => array(
		'title'     => 'Need Georgian tax or legal structuring?',
		'text'      => 'Work with licensed Georgian tax advisors on 183-day / HNWI residency, VAT, corporate tax, and Revenue Service compliance.',
		'btn_label' => 'Explore Tax Residency Service',
		'btn_url'   => 'tax-residency-georgia',
		'links'     => array(
			array(
				'label' => 'Accounting Services',
				'url'   => 'accounting-services-georgia',
			),
			array(
				'label' => 'Legal Support',
				'url'   => 'legal-services-georgia',
			),
		),
	),
	'real_estate'  => array(
		'title'     => 'Buying property in Georgia safely—even remotely?',
		'text'      => 'Independent legal due diligence, developer contract review, PoA closing, and Public Registry title transfer.',
		'btn_label' => 'Explore Real Estate Legal Support',
		'btn_url'   => 'real-estate-legal-support',
		'links'     => array(
			array(
				'label' => 'Residency by Property',
				'url'   => 'real-estate-residency',
			),
			array(
				'label' => 'Georgian Bank Account',
				'url'   => 'bank-account-georgia',
			),
		),
	),
	'crypto_lic'   => array(
		'title'     => 'Setting up a VASP or crypto structure in Georgia?',
		'text'      => 'Full National Bank of Georgia licensing, AML/KYC policies, and compliant corporate banking for crypto businesses.',
		'btn_label' => 'Explore Crypto License Service',
		'btn_url'   => 'crypto-license-georgia',
		'links'     => array(
			array(
				'label' => 'Company Registration',
				'url'   => 'company-registration-georgia',
			),
			array(
				'label' => 'Corporate Banking',
				'url'   => 'corporate-bank-account-georgia',
			),
		),
	),
	'apostille'    => array(
		'title'     => 'Need documents notarized or apostilled in Georgia?',
		'text'      => 'Fast certified translations, notarization, and apostille/legalization handled locally in Tbilisi with worldwide courier delivery.',
		'btn_label' => 'Explore Apostille & Notary Service',
		'btn_url'   => 'apostille-notary-legalization',
		'links'     => array(
			array(
				'label' => 'Legal Services',
				'url'   => 'legal-services-georgia',
			),
			array(
				'label' => 'Visa & Residency',
				'url'   => 'visa-residency-georgia',
			),
		),
	),
);
