<?php
/**
 * PB Services — Post CTA Topic Configuration
 *
 * Lazy-loaded by public/post-cta.php only on single posts when post_cta_enabled is on.
 * Returns a plain array (no constants) so missing site files never trigger errors.
 *
 * @package Fralenuvole
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	// Restrict to EN until RU/AR/ZH headlines are translated in Polylang Strings (empty array = all languages, array( 'en' ) = English only).
	'languages'           => array(),
	// Empty array targets all eligible posts; non-empty restricts to specific post IDs.
	'target_post_ids'     => array(),
	// Canonical default-language category slugs match 'clusters' directly (translated categories auto-resolve).
	'category_map'        => array(
		'finance-investment' => 'bank-account',
	),
	'excluded_categories' => array(
		'life-georgia',
	),
	'clusters'            => array(
		'bank-account'         => array(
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
		'ie'                   => array(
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
		'company-registration' => array(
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
		'visa-residency'       => array(
			'title'     => 'Applying for a Georgian residence permit?',
			'text'      => 'Our immigration lawyers prepare your application, translations, and Public Service Hall filing to avoid preventable refusals.',
			'btn_label' => 'Explore Visa & Residency Service',
			'btn_url'   => 'visa-residency-georgia',
			'links'     => array(
				array(
					'label' => 'Work Permit',
					'url'   => 'work-permit-georgia',
				),
				array(
					'label' => 'Tax Residency',
					'url'   => 'tax-residency-georgia',
				),
			),
		),
		'work-permit'          => array(
			'title'     => 'Need a work permit in Georgia?',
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
		'law-taxes'            => array(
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
		'real-estate'          => array(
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
		'licensing'            => array(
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
		'apostille'            => array(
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
		'hr-outsourcing'       => array(
			'title'     => 'Hiring staff in Georgia without an in-house HR team?',
			'text'      => 'Our Tbilisi HR and legal specialists handle recruiting, bilingual contracts, monthly payroll, Work Permits, and Employer of Record hiring.',
			'btn_label' => 'Explore HR Outsourcing Service',
			'btn_url'   => 'hr-outsourcing-georgia',
			'links'     => array(
				array(
					'label' => 'Company Registration',
					'url'   => 'company-registration-georgia',
				),
				array(
					'label' => 'Work Permit',
					'url'   => 'work-permit-georgia',
				),
			),
		),
		'close-business'       => array(
			'title'     => 'Closing a company or IE in Georgia?',
			'text'      => 'Our Tbilisi legal and accounting team handles final Revenue Service filings, tax clearances, and Public Registry liquidation remotely.',
			'btn_label' => 'Explore Business Closure Service',
			'btn_url'   => 'close-business-georgia',
			'links'     => array(
				array(
					'label' => 'Accounting Recovery',
					'url'   => 'accounting-recovery-audit-georgia',
				),
				array(
					'label' => 'Legal Services',
					'url'   => 'legal-services-georgia',
				),
			),
		),
	),
);
