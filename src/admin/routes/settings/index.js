/**
 * Settings screen (#/settings, managers only): connection, privacy &
 * playback, embedding, uploads, captions, signing key, webhook, storage.
 */

/**
 * External dependencies
 */
import { useQuery, useQueryClient } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	ExternalLink,
	Flex,
	FormTokenField,
	Notice,
	Spinner,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { dateI18n, getSettings as getDateSettings } from '@wordpress/date';

/**
 * Internal dependencies
 */
import {
	getSettings,
	saveSettings,
	verifyConnection,
	createSigningKey,
	registerWebhook,
	unregisterWebhook,
} from '../../../shared/api';
import { useAdminConfig } from '../../config';
import { useNavigationGuard } from '../../router';
import useNotices from '../../hooks/use-notices';
import useBeforeUnload from '../../hooks/use-before-unload';
import FetchError from '../../components/fetch-error';
import StorageMeter from '../../components/storage-meter';
import CopyButton from '../../components/copy-button';
import ConfirmModal from '../../components/confirm-modal';

const SETTINGS_KEY = [ 'vbfc', 'settings' ];

const EDITABLE = [
	'account_id',
	'customer_code',
	'private_for_site',
	'auto_captions',
	'captions_language',
	'preload_disabled',
	'download_disabled',
	'restrict_origins',
	'allowed_origins',
	'delete_remote',
	'auto_upload',
	'token_ttl',
];

function pickEditable( settings ) {
	const values = {};
	EDITABLE.forEach( ( key ) => {
		values[ key ] = settings?.[ key ];
	} );
	values.allowed_origins = Array.isArray( values.allowed_origins )
		? values.allowed_origins
		: [];
	values.token_ttl = Number( values.token_ttl ) || 3600;
	values.account_id = values.account_id || '';
	values.customer_code = values.customer_code || '';
	values.captions_language = values.captions_language || '';
	values.api_token = '';
	return values;
}

function sanitizeHost( token ) {
	const value = String( token || '' )
		.trim()
		.toLowerCase()
		.replace( /^[a-z]+:\/\//, '' )
		.replace( /\/.*$/, '' );
	return /^(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)*(:\d{1,5})?$/.test( value )
		? value
		: '';
}

function Section( { title, description, children } ) {
	return (
		<Card className="vbfc-settings-section">
			<CardHeader>
				<div>
					<h2>{ title }</h2>
					{ description && (
						<p className="vbfc-help">{ description }</p>
					) }
				</div>
			</CardHeader>
			<CardBody>{ children }</CardBody>
		</Card>
	);
}

function ConnectionStatus( { connection, isConfigured } ) {
	if ( ! connection ) {
		return null;
	}
	const checked = connection.checked_at
		? dateI18n(
				getDateSettings().formats.datetime || 'F j, Y g:i a',
				new Date( connection.checked_at * 1000 )
			)
		: '';
	if ( connection.ok ) {
		return (
			<Notice
				status={ isConfigured ? 'success' : 'warning' }
				isDismissible={ false }
			>
				{ isConfigured
					? __(
							'Connected to Cloudflare Stream.',
							'video-block-for-cloudflare'
						)
					: __(
							'Connected, but the customer subdomain could not be detected yet.',
							'video-block-for-cloudflare'
						) }
				{ checked &&
					' ' +
						sprintf(
							/* translators: %s: date */
							__(
								'Last checked %s.',
								'video-block-for-cloudflare'
							),
							checked
						) }
			</Notice>
		);
	}
	if ( ! connection.error && ! connection.checked_at ) {
		return null;
	}
	return (
		<Notice status="error" isDismissible={ false }>
			{ connection.error ||
				__( 'Not connected.', 'video-block-for-cloudflare' ) }
			{ checked &&
				' ' +
					sprintf(
						/* translators: %s: date */
						__( 'Last checked %s.', 'video-block-for-cloudflare' ),
						checked
					) }
		</Notice>
	);
}

export default function SettingsScreen() {
	const { config, setConfigured, updateSettings } = useAdminConfig();
	const queryClient = useQueryClient();
	const notices = useNotices();
	const [ values, setValues ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ testing, setTesting ] = useState( false );
	const [ keyBusy, setKeyBusy ] = useState( false );
	const [ hookBusy, setHookBusy ] = useState( false );
	const [ editCustomerCode, setEditCustomerCode ] = useState( false );
	const [ confirm, setConfirm ] = useState( null );

	const { data, isLoading, isError, error, refetch } = useQuery( {
		queryKey: SETTINGS_KEY,
		queryFn: getSettings,
		enabled: !! config.canManageOptions,
	} );

	useEffect( () => {
		if ( data ) {
			setValues( pickEditable( data ) );
		}
	}, [ data ] );

	const base = useMemo(
		() => ( data ? pickEditable( data ) : null ),
		[ data ]
	);
	const changes = useMemo( () => {
		if ( ! values || ! base ) {
			return {};
		}
		const diff = {};
		Object.keys( values ).forEach( ( key ) => {
			if (
				JSON.stringify( values[ key ] ) !==
				JSON.stringify( base[ key ] )
			) {
				diff[ key ] = values[ key ];
			}
		} );
		return diff;
	}, [ values, base ] );
	const isDirty = Object.keys( changes ).length > 0;

	useBeforeUnload( isDirty );
	useNavigationGuard(
		isDirty,
		__(
			'You have unsaved settings. Leave without saving?',
			'video-block-for-cloudflare'
		)
	);

	const applyResult = ( result ) => {
		if ( ! result || typeof result !== 'object' ) {
			return;
		}
		queryClient.setQueryData( SETTINGS_KEY, result );
		updateSettings( result );
		if ( typeof result.is_configured === 'boolean' ) {
			setConfigured( result.is_configured );
		}
		queryClient.invalidateQueries( { queryKey: [ 'vbfc', 'storage' ] } );
	};

	if ( ! config.canManageOptions ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ __(
					'You do not have permission to manage these settings.',
					'video-block-for-cloudflare'
				) }
			</Notice>
		);
	}
	if ( isLoading || ( data && ! values ) ) {
		return <Spinner />;
	}
	if ( isError || ! data ) {
		return <FetchError error={ error } onRetry={ refetch } />;
	}

	const setField = ( key, value ) =>
		setValues( ( prev ) => ( { ...prev, [ key ]: value } ) );

	const onSave = async () => {
		setSaving( true );
		try {
			const payload = { ...changes };
			if ( ! payload.api_token ) {
				delete payload.api_token;
			}
			if ( payload.token_ttl !== undefined ) {
				payload.token_ttl = Math.min(
					86400,
					Math.max( 300, parseInt( payload.token_ttl, 10 ) || 3600 )
				);
			}
			const result = await saveSettings( payload );
			applyResult( result );
			setValues( pickEditable( result ) );
			notices.success(
				__( 'Settings saved.', 'video-block-for-cloudflare' )
			);
		} catch ( e ) {
			notices.error( e );
		} finally {
			setSaving( false );
		}
	};

	const onTest = async () => {
		setTesting( true );
		try {
			const connection = await verifyConnection();
			const fresh = await getSettings();
			applyResult( {
				...fresh,
				connection: connection || fresh.connection,
			} );
			if ( connection?.ok ) {
				notices.success(
					__(
						'Connection to Cloudflare Stream works.',
						'video-block-for-cloudflare'
					)
				);
			} else {
				notices.error(
					connection?.error ||
						__( 'Connection failed.', 'video-block-for-cloudflare' )
				);
			}
		} catch ( e ) {
			notices.error( e );
		} finally {
			setTesting( false );
		}
	};

	const onCreateKey = async () => {
		setKeyBusy( true );
		try {
			await createSigningKey();
			applyResult( await getSettings() );
			notices.success(
				__(
					'Signing key created. Private videos can now be played.',
					'video-block-for-cloudflare'
				)
			);
		} catch ( e ) {
			notices.error( e );
		} finally {
			setKeyBusy( false );
			setConfirm( null );
		}
	};

	const onWebhook = async ( register ) => {
		setHookBusy( true );
		try {
			if ( register ) {
				await registerWebhook();
			} else {
				await unregisterWebhook();
			}
			applyResult( await getSettings() );
			notices.success(
				register
					? __( 'Webhook registered.', 'video-block-for-cloudflare' )
					: __( 'Webhook removed.', 'video-block-for-cloudflare' )
			);
		} catch ( e ) {
			notices.error( e );
		} finally {
			setHookBusy( false );
			setConfirm( null );
		}
	};

	const hasCredentials =
		!! ( data.account_id || data.account_id_from_constant ) &&
		!! ( data.api_token_set || data.api_token_from_constant );

	return (
		<div className="vbfc-screen vbfc-screen--settings">
			<div className="vbfc-screen__header">
				<h2>{ __( 'Settings', 'video-block-for-cloudflare' ) }</h2>
				<Button
					variant="primary"
					onClick={ onSave }
					disabled={ ! isDirty || saving }
					isBusy={ saving }
					__next40pxDefaultSize
				>
					{ __( 'Save settings', 'video-block-for-cloudflare' ) }
				</Button>
			</div>

			<Section
				title={ __( 'Connection', 'video-block-for-cloudflare' ) }
				description={ __(
					'Your Cloudflare account ID and an API token with the “Account › Stream › Edit” permission. Add “Account Analytics › Read” to enable stats.',
					'video-block-for-cloudflare'
				) }
			>
				<ConnectionStatus
					connection={ data.connection }
					isConfigured={ data.is_configured }
				/>
				<TextControl
					label={ __( 'Account ID', 'video-block-for-cloudflare' ) }
					value={ values.account_id }
					onChange={ ( v ) => setField( 'account_id', v.trim() ) }
					disabled={ !! data.account_id_from_constant }
					help={
						data.account_id_from_constant
							? __(
									'Defined by the VBFC_ACCOUNT_ID constant in wp-config.php.',
									'video-block-for-cloudflare'
								)
							: undefined
					}
					autoComplete="off"
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<TextControl
					label={ __( 'API token', 'video-block-for-cloudflare' ) }
					type="password"
					value={ values.api_token }
					onChange={ ( v ) => setField( 'api_token', v.trim() ) }
					disabled={ !! data.api_token_from_constant }
					placeholder={
						data.api_token_set
							? __(
									'Token saved — enter a new one to replace it',
									'video-block-for-cloudflare'
								)
							: ''
					}
					help={
						data.api_token_from_constant
							? __(
									'Defined by the VBFC_API_TOKEN constant in wp-config.php.',
									'video-block-for-cloudflare'
								)
							: __(
									'Stored server-side and never sent to the browser.',
									'video-block-for-cloudflare'
								)
					}
					autoComplete="new-password"
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<div className="vbfc-settings__customer-code">
					{ editCustomerCode ? (
						<TextControl
							label={ __(
								'Customer subdomain code',
								'video-block-for-cloudflare'
							) }
							value={ values.customer_code }
							onChange={ ( v ) =>
								setField(
									'customer_code',
									v
										.trim()
										.toLowerCase()
										.replace( /^customer-/, '' )
										.replace( /[^a-z0-9]/g, '' )
								)
							}
							help={ __(
								'The code in customer-<code>.cloudflarestream.com. Normally detected automatically.',
								'video-block-for-cloudflare'
							) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					) : (
						<p>
							<strong>
								{ __(
									'Customer subdomain:',
									'video-block-for-cloudflare'
								) }
							</strong>{ ' ' }
							{ values.customer_code ? (
								<code>{ `customer-${ values.customer_code }.cloudflarestream.com` }</code>
							) : (
								<em>
									{ __(
										'Not detected yet (test the connection after uploading a video).',
										'video-block-for-cloudflare'
									) }
								</em>
							) }{ ' ' }
							<Button
								variant="link"
								onClick={ () => setEditCustomerCode( true ) }
							>
								{ __( 'Edit', 'video-block-for-cloudflare' ) }
							</Button>
						</p>
					) }
				</div>
				<Button
					variant="secondary"
					onClick={ onTest }
					isBusy={ testing }
					disabled={ testing || ! hasCredentials || isDirty }
					__next40pxDefaultSize
				>
					{ __( 'Test connection', 'video-block-for-cloudflare' ) }
				</Button>
				{ isDirty && (
					<p className="vbfc-help">
						{ __(
							'Save your changes before testing the connection.',
							'video-block-for-cloudflare'
						) }
					</p>
				) }
			</Section>

			<Section
				title={ __(
					'Privacy & playback',
					'video-block-for-cloudflare'
				) }
			>
				<ToggleControl
					label={ __(
						'Make videos private by default',
						'video-block-for-cloudflare'
					) }
					help={ __(
						'Videos set to “Site default” require signed URLs and only play for visitors who can view the post embedding them.',
						'video-block-for-cloudflare'
					) }
					checked={ !! values.private_for_site }
					onChange={ ( v ) => setField( 'private_for_site', v ) }
					__nextHasNoMarginBottom
				/>
				<TextControl
					type="number"
					label={ __(
						'Signed URL lifetime (seconds)',
						'video-block-for-cloudflare'
					) }
					value={ values.token_ttl }
					min={ 300 }
					max={ 86400 }
					step={ 60 }
					onChange={ ( v ) =>
						setField( 'token_ttl', v === '' ? '' : Number( v ) )
					}
					help={ __(
						'How long a playback token for a private video stays valid (300–86400).',
						'video-block-for-cloudflare'
					) }
					__next40pxDefaultSize
				/>
				<ToggleControl
					label={ __(
						'Disable video preloading',
						'video-block-for-cloudflare'
					) }
					help={ __(
						'Players will not load any video data until the visitor presses play. Saves bandwidth.',
						'video-block-for-cloudflare'
					) }
					checked={ !! values.preload_disabled }
					onChange={ ( v ) => setField( 'preload_disabled', v ) }
					__nextHasNoMarginBottom
				/>
				<ToggleControl
					label={ __(
						'Disable downloads site-wide',
						'video-block-for-cloudflare'
					) }
					help={ __(
						'Hides the download button for every video, regardless of per-video settings.',
						'video-block-for-cloudflare'
					) }
					checked={ !! values.download_disabled }
					onChange={ ( v ) => setField( 'download_disabled', v ) }
					__nextHasNoMarginBottom
				/>
			</Section>

			<Section title={ __( 'Embedding', 'video-block-for-cloudflare' ) }>
				<ToggleControl
					label={ __(
						'Restrict embedding to this site',
						'video-block-for-cloudflare'
					) }
					help={ __(
						'New uploads only play on this site’s domain and the extra domains below (Cloudflare “allowed origins”).',
						'video-block-for-cloudflare'
					) }
					checked={ !! values.restrict_origins }
					onChange={ ( v ) => setField( 'restrict_origins', v ) }
					__nextHasNoMarginBottom
				/>
				{ values.restrict_origins && (
					<FormTokenField
						label={ __(
							'Additional allowed domains',
							'video-block-for-cloudflare'
						) }
						value={ values.allowed_origins }
						onChange={ ( tokens ) =>
							setField( 'allowed_origins', [
								...new Set(
									tokens
										.map( ( t ) =>
											sanitizeHost( t?.value ?? t )
										)
										.filter( Boolean )
								),
							] )
						}
						placeholder={ __(
							'example.com, *.example.org',
							'video-block-for-cloudflare'
						) }
						__experimentalShowHowTo={ false }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				) }
			</Section>

			<Section title={ __( 'Uploads', 'video-block-for-cloudflare' ) }>
				<ToggleControl
					label={ __(
						'Automatically upload new Media Library videos to Cloudflare Stream',
						'video-block-for-cloudflare'
					) }
					checked={ !! values.auto_upload }
					onChange={ ( v ) => setField( 'auto_upload', v ) }
					__nextHasNoMarginBottom
				/>
				<ToggleControl
					label={ __(
						'Delete videos from Cloudflare Stream when deleted from the Media Library',
						'video-block-for-cloudflare'
					) }
					checked={ !! values.delete_remote }
					onChange={ ( v ) => setField( 'delete_remote', v ) }
					__nextHasNoMarginBottom
				/>
			</Section>

			<Section title={ __( 'Captions', 'video-block-for-cloudflare' ) }>
				<ToggleControl
					label={ __(
						'Generate captions automatically',
						'video-block-for-cloudflare'
					) }
					help={ __(
						'Uses Cloudflare AI captions when a video finishes processing.',
						'video-block-for-cloudflare'
					) }
					checked={ !! values.auto_captions }
					onChange={ ( v ) => setField( 'auto_captions', v ) }
					__nextHasNoMarginBottom
				/>
				<TextControl
					label={ __(
						'Caption language',
						'video-block-for-cloudflare'
					) }
					value={ values.captions_language }
					onChange={ ( v ) =>
						setField(
							'captions_language',
							v
								.trim()
								.toLowerCase()
								.replace( /[^a-z-]/g, '' )
						)
					}
					placeholder={
						( config.locale || 'en' ).split( /[_-]/ )[ 0 ]
					}
					help={ __(
						'Language code such as “en”. Leave empty to use the site language.',
						'video-block-for-cloudflare'
					) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</Section>

			<Section
				title={ __( 'Signing key', 'video-block-for-cloudflare' ) }
				description={ __(
					'Private videos are played with short-lived tokens signed on your server. This needs a Stream signing key.',
					'video-block-for-cloudflare'
				) }
			>
				{ data.signing_key_id ? (
					<p>
						{ __( 'Key ID:', 'video-block-for-cloudflare' ) }{ ' ' }
						<code>{ data.signing_key_id }</code>{ ' ' }
						{ data.can_sign ? (
							<span className="vbfc-status-badge is-success">
								{ __( 'Ready', 'video-block-for-cloudflare' ) }
							</span>
						) : (
							<span className="vbfc-status-badge is-error">
								{ __(
									'Cannot sign (OpenSSL missing?)',
									'video-block-for-cloudflare'
								) }
							</span>
						) }
					</p>
				) : (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'No signing key yet. Private videos will not play until you create one.',
							'video-block-for-cloudflare'
						) }
					</Notice>
				) }
				<Button
					variant="secondary"
					onClick={ () =>
						data.signing_key_id
							? setConfirm( 'key' )
							: onCreateKey()
					}
					isBusy={ keyBusy }
					disabled={ keyBusy || ! data.is_configured }
					__next40pxDefaultSize
				>
					{ data.signing_key_id
						? __(
								'Rotate signing key',
								'video-block-for-cloudflare'
							)
						: __(
								'Create signing key',
								'video-block-for-cloudflare'
							) }
				</Button>
			</Section>

			<Section
				title={ __( 'Webhook', 'video-block-for-cloudflare' ) }
				description={ __(
					'Cloudflare notifies your site as soon as a video finishes processing. Without it, the plugin polls for status changes.',
					'video-block-for-cloudflare'
				) }
			>
				<Notice status="info" isDismissible={ false }>
					{ __(
						'Cloudflare allows only one webhook per account. Registering here replaces any webhook used by another site or app on the same account.',
						'video-block-for-cloudflare'
					) }
				</Notice>
				<p>
					<strong>
						{ __( 'Status:', 'video-block-for-cloudflare' ) }
					</strong>{ ' ' }
					{ data.webhook_registered
						? __( 'Registered', 'video-block-for-cloudflare' )
						: __( 'Not registered', 'video-block-for-cloudflare' ) }
				</p>
				{ data.webhook_url && (
					<p className="vbfc-settings__webhook-url">
						<code>{ data.webhook_url }</code>{ ' ' }
						<CopyButton text={ data.webhook_url } />
					</p>
				) }
				<Flex justify="flex-start" gap={ 2 }>
					{ data.webhook_registered ? (
						<>
							<Button
								variant="secondary"
								onClick={ () => onWebhook( true ) }
								isBusy={ hookBusy }
								disabled={ hookBusy || ! data.is_configured }
								__next40pxDefaultSize
							>
								{ __(
									'Re-register',
									'video-block-for-cloudflare'
								) }
							</Button>
							<Button
								variant="tertiary"
								isDestructive
								onClick={ () => setConfirm( 'unhook' ) }
								disabled={ hookBusy }
								__next40pxDefaultSize
							>
								{ __(
									'Unregister',
									'video-block-for-cloudflare'
								) }
							</Button>
						</>
					) : (
						<Button
							variant="secondary"
							onClick={ () => setConfirm( 'hook' ) }
							isBusy={ hookBusy }
							disabled={ hookBusy || ! data.is_configured }
							__next40pxDefaultSize
						>
							{ __(
								'Register webhook',
								'video-block-for-cloudflare'
							) }
						</Button>
					) }
				</Flex>
			</Section>

			<Section title={ __( 'Storage', 'video-block-for-cloudflare' ) }>
				{ data.is_configured ? (
					<StorageMeter />
				) : (
					<p className="vbfc-help">
						{ __(
							'Connect your account to see storage usage.',
							'video-block-for-cloudflare'
						) }
					</p>
				) }
				<p>
					<ExternalLink href="https://dash.cloudflare.com/?to=/:account/stream">
						{ __(
							'Open Cloudflare Stream dashboard',
							'video-block-for-cloudflare'
						) }
					</ExternalLink>
				</p>
			</Section>

			{ confirm === 'key' && (
				<ConfirmModal
					title={ __(
						'Rotate signing key?',
						'video-block-for-cloudflare'
					) }
					confirmLabel={ __(
						'Rotate key',
						'video-block-for-cloudflare'
					) }
					onConfirm={ onCreateKey }
					onClose={ () => setConfirm( null ) }
				>
					<p>
						{ __(
							'A new key will be created and used for new playback tokens. Tokens already issued with the old key keep working until they expire.',
							'video-block-for-cloudflare'
						) }
					</p>
				</ConfirmModal>
			) }
			{ confirm === 'hook' && (
				<ConfirmModal
					title={ __(
						'Register webhook?',
						'video-block-for-cloudflare'
					) }
					confirmLabel={ __(
						'Register',
						'video-block-for-cloudflare'
					) }
					destructive={ false }
					onConfirm={ () => onWebhook( true ) }
					onClose={ () => setConfirm( null ) }
				>
					<p>
						{ __(
							'This replaces any existing Stream webhook on your Cloudflare account. Other sites using the same account will stop receiving notifications.',
							'video-block-for-cloudflare'
						) }
					</p>
				</ConfirmModal>
			) }
			{ confirm === 'unhook' && (
				<ConfirmModal
					title={ __(
						'Unregister webhook?',
						'video-block-for-cloudflare'
					) }
					confirmLabel={ __(
						'Unregister',
						'video-block-for-cloudflare'
					) }
					onConfirm={ () => onWebhook( false ) }
					onClose={ () => setConfirm( null ) }
				>
					<p>
						{ __(
							'Cloudflare will stop notifying this site. Processing status will be updated by polling instead.',
							'video-block-for-cloudflare'
						) }
					</p>
				</ConfirmModal>
			) }
		</div>
	);
}
