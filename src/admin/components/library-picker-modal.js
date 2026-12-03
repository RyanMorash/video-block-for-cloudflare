/**
 * Searchable, multi-select picker of Stream attachments (used by the
 * playlist editor's "Add videos").
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	Flex,
	Modal,
	SearchControl,
	Spinner,
} from '@wordpress/components';
import { useState, useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { useMediaQuery } from '../hooks/use-library';
import { Thumbnail } from '../routes/library/fields';
import FetchError from './fetch-error';

const PER_PAGE = 20;

/**
 * @param {Object}   props          Props.
 * @param {string[]} props.exclude  UIDs already chosen.
 * @param {Function} props.onSelect Called with selected rows.
 * @param {Function} props.onClose  Close handler.
 * @return {Element} Modal.
 */
export default function LibraryPickerModal( {
	exclude = [],
	onSelect,
	onClose,
} ) {
	const [ search, setSearch ] = useState( '' );
	const [ debounced, setDebounced ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ selected, setSelected ] = useState( {} );

	useEffect( () => {
		const timer = setTimeout( () => {
			setDebounced( search );
			setPage( 1 );
		}, 350 );
		return () => clearTimeout( timer );
	}, [ search ] );

	const { data, isLoading, isError, error, refetch } = useMediaQuery(
		{
			search: debounced,
			page,
			perPage: PER_PAGE,
			sort: { field: 'date', direction: 'desc' },
			filters: [],
		},
		{ vbfc_only: 1 }
	);

	const items = ( data?.items || [] ).filter( ( item ) => item.uid );
	const selectedRows = Object.values( selected );

	const toggle = ( item, checked ) => {
		setSelected( ( prev ) => {
			const next = { ...prev };
			if ( checked ) {
				next[ item.uid ] = item;
			} else {
				delete next[ item.uid ];
			}
			return next;
		} );
	};

	return (
		<Modal
			title={ __( 'Add videos', 'video-block-for-cloudflare' ) }
			onRequestClose={ onClose }
			size="medium"
			className="vbfc-library-picker"
		>
			<SearchControl
				value={ search }
				onChange={ setSearch }
				label={ __( 'Search videos', 'video-block-for-cloudflare' ) }
				__nextHasNoMarginBottom
			/>
			{ isError && <FetchError error={ error } onRetry={ refetch } /> }
			{ isLoading ? (
				<Spinner />
			) : (
				<ul className="vbfc-library-picker__list">
					{ items.map( ( item ) => {
						const already = exclude.includes( item.uid );
						return (
							<li
								key={ item.uid }
								className={ already ? 'is-disabled' : '' }
							>
								<CheckboxControl
									checked={
										already || !! selected[ item.uid ]
									}
									disabled={ already }
									onChange={ ( checked ) =>
										toggle( item, checked )
									}
									label={
										<span className="vbfc-library-picker__item">
											<Thumbnail item={ item } />
											<span className="vbfc-library-picker__title">
												{ item.title || item.uid }
												{ already && (
													<em>
														{ ' ' }
														{ __(
															'(already in playlist)',
															'video-block-for-cloudflare'
														) }
													</em>
												) }
											</span>
										</span>
									}
									__nextHasNoMarginBottom
								/>
							</li>
						);
					} ) }
					{ ! items.length && (
						<li className="vbfc-library-picker__empty">
							{ __(
								'No videos found.',
								'video-block-for-cloudflare'
							) }
						</li>
					) }
				</ul>
			) }
			<Flex justify="space-between" className="vbfc-modal-actions">
				<Flex justify="flex-start" gap={ 2 } expanded={ false }>
					<Button
						variant="tertiary"
						size="compact"
						disabled={ page <= 1 }
						onClick={ () =>
							setPage( ( p ) => Math.max( 1, p - 1 ) )
						}
					>
						{ __( 'Previous', 'video-block-for-cloudflare' ) }
					</Button>
					<span>
						{ sprintf(
							/* translators: 1: page, 2: total pages */
							__(
								'Page %1$d of %2$d',
								'video-block-for-cloudflare'
							),
							page,
							Math.max( 1, data?.totalPages || 1 )
						) }
					</span>
					<Button
						variant="tertiary"
						size="compact"
						disabled={ page >= ( data?.totalPages || 1 ) }
						onClick={ () => setPage( ( p ) => p + 1 ) }
					>
						{ __( 'Next', 'video-block-for-cloudflare' ) }
					</Button>
				</Flex>
				<Flex justify="flex-end" gap={ 2 } expanded={ false }>
					<Button
						variant="tertiary"
						onClick={ onClose }
						__next40pxDefaultSize
					>
						{ __( 'Cancel', 'video-block-for-cloudflare' ) }
					</Button>
					<Button
						variant="primary"
						disabled={ ! selectedRows.length }
						onClick={ () => onSelect( selectedRows ) }
						__next40pxDefaultSize
					>
						{ selectedRows.length
							? sprintf(
									/* translators: %d: number of selected videos */
									__(
										'Add %d videos',
										'video-block-for-cloudflare'
									),
									selectedRows.length
								)
							: __( 'Add videos', 'video-block-for-cloudflare' ) }
					</Button>
				</Flex>
			</Flex>
		</Modal>
	);
}
