/**
 * Onboarding gate shown until the Cloudflare connection is configured.
 * Port of VideoPress ConnectionGate, adapted to API-token credentials.
 */

/**
 * External dependencies
 */
import { useQueryClient } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	ExternalLink,
	Notice,
	TextControl,
} from '@wordpress/components';
import { useState, createInterpolateElement } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { saveSettings } from '../../shared/api';
import { useAdminConfig } from '../config';
import { Link } from '../router';
import { errorMessage } from '../utils';

function SetupForm() {
	const { config, setConfigured, updateSettings } = useAdminConfig();
	const queryClient = useQueryClient();
	const settings = config.settings || {};
	const [ accountId, setAccountId ] = useState( settings.account_id || '' );
	const [ token, setToken ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( settings.connection?.error || '' );

	const onSubmit = async ( event ) => {
		event.preventDefault();
		setBusy( true );
		setError( '' );
		try {
			const payload = { account_id: accountId.trim() };
			if ( token.trim() ) {
				payload.api_token = token.trim();
			}
			const result = await saveSettings( payload );
			queryClient.setQueryData( [ 'vbfc', 'settings' ], result );
			updateSettings( result );
			if ( result?.is_configured ) {
				setConfigured( true );
			} else {
				setError(
					result?.connection?.error ||
						__(
							'Could not connect to Cloudflare Stream. Check the account ID and that the token has the Stream:Edit permission.',
							'video-block-for-cloudflare'
						)
				);
			}
		} catch ( e ) {
			setError( errorMessage( e ) );
		} finally {
			setBusy( false );
		}
	};

	return (
		<form onSubmit={ onSubmit } className="vbfc-setup-form">
			<ol className="vbfc-setup-form__steps">
				<li>
					{ createInterpolateElement(
						__(
							'Open the <a>Cloudflare dashboard</a> and copy your Account ID (shown on the Stream page and in the account overview).',
							'video-block-for-cloudflare'
						),
						{
							a: (
								<ExternalLink href="https://dash.cloudflare.com/?to=/:account/stream" />
							),
						}
					) }
				</li>
				<li>
					{ createInterpolateElement(
						__(
							'Create an <a>API token</a> with the permission “Account › Stream › Edit” (optionally “Account Analytics › Read” for stats).',
							'video-block-for-cloudflare'
						),
						{
							a: (
								<ExternalLink href="https://dash.cloudflare.com/profile/api-tokens" />
							),
						}
					) }
				</li>
				<li>
					{ __(
						'Paste both below. Your customer subdomain is detected automatically.',
						'video-block-for-cloudflare'
					) }
				</li>
			</ol>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<TextControl
				label={ __( 'Account ID', 'video-block-for-cloudflare' ) }
				value={ accountId }
				onChange={ setAccountId }
				disabled={ !! settings.account_id_from_constant }
				help={
					settings.account_id_from_constant
						? __(
								'Defined by the VBFC_ACCOUNT_ID constant.',
								'video-block-for-cloudflare'
							)
						: undefined
				}
				autoComplete="off"
				required
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			<TextControl
				label={ __( 'API token', 'video-block-for-cloudflare' ) }
				type="password"
				value={ token }
				onChange={ setToken }
				disabled={ !! settings.api_token_from_constant }
				placeholder={
					settings.api_token_set
						? __(
								'Saved — leave empty to keep it',
								'video-block-for-cloudflare'
							)
						: ''
				}
				help={
					settings.api_token_from_constant
						? __(
								'Defined by the VBFC_API_TOKEN constant.',
								'video-block-for-cloudflare'
							)
						: undefined
				}
				autoComplete="new-password"
				__next40pxDefaultSize
				__nextHasNoMarginBottom
			/>
			<Button
				type="submit"
				variant="primary"
				isBusy={ busy }
				disabled={
					busy ||
					( ! accountId.trim() &&
						! settings.account_id_from_constant )
				}
				__next40pxDefaultSize
			>
				{ __(
					'Save & verify connection',
					'video-block-for-cloudflare'
				) }
			</Button>
			<p className="vbfc-setup-form__more">
				<Link to="/settings">
					{ __( 'Go to all settings', 'video-block-for-cloudflare' ) }
				</Link>
			</p>
		</form>
	);
}

/**
 * Renders the setup card instead of `children` until configured.
 *
 * @param {Object} props          Props.
 * @param {Object} props.route    Current route.
 * @param {*}      props.children Content.
 * @return {Element} Gate.
 */
export default function CredentialsGate( { route, children } ) {
	const { config, isConfigured } = useAdminConfig();
	if ( isConfigured || route.name === 'settings' ) {
		return children;
	}
	return (
		<Card className="vbfc-credentials-gate">
			<CardHeader>
				<h2>
					{ __(
						'Connect Cloudflare Stream',
						'video-block-for-cloudflare'
					) }
				</h2>
			</CardHeader>
			<CardBody>
				{ config.canManageOptions ? (
					<SetupForm />
				) : (
					<p>
						{ __(
							'Cloudflare Stream is not connected yet. Please ask a site administrator to add the Cloudflare account ID and API token in the plugin settings.',
							'video-block-for-cloudflare'
						) }
					</p>
				) }
			</CardBody>
		</Card>
	);
}
