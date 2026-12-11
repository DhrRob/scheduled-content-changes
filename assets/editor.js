/**
 * Scheduled Content Changes controls for the post and page block editor.
 *
 * @package ScheduledContentChanges
 */

(function (wp) {
	'use strict';

	const {
		apiFetch,
		coreData,
		data,
		date,
		editor,
		element,
		hooks,
		notices,
		plugins,
	} = wp;
	const {
		Button,
		CheckboxControl,
		DatePicker,
		DropdownMenu,
		Flex,
		Modal,
		Notice,
		Spinner,
		TextControl,
	} = wp.components;
	const {
		createElement: el,
		Fragment,
		createPortal,
		useCallback,
		useEffect,
		useRef,
		useState,
	} = element;
	const { __, _x, sprintf } = wp.i18n;
	const lock = 'scheduled-content-changes/concept';
	let conceptToOpen = window.scheduledContentChangesConcept;
	const actions = {
		concept: __('Save as concept', 'scheduled-content-changes'),
		schedule: __('Schedule changes', 'scheduled-content-changes'),
		unschedule: __('Return to concept', 'scheduled-content-changes'),
		publish: __('Publish changes now', 'scheduled-content-changes'),
		discard: __('Discard pending changes', 'scheduled-content-changes'),
	};

	/**
	 * Creates a decorative icon from the bundled Gutenberg SVG symbols.
	 *
	 * @since 0.1.0
	 *
	 * @param {string} name Gutenberg icon slug.
	 * @return {Element} Icon for a WordPress editor control.
	 */
	function editorIcon(name) {
		return el(
			'svg',
			{ viewBox: '0 0 24 24', 'aria-hidden': true, focusable: 'false' },
			el('use', { href: '#scheduled-content-changes-icon-' + name })
		);
	}

	/**
	 * Reads a property from a nested editor or REST record.
	 *
	 * @since 0.1.0
	 *
	 * @param {Object} record Record to read.
	 * @param {string} path   Dot-separated property path.
	 * @return {*} Property value.
	 */
	function read(record, path) {
		return path.split('.').reduce((value, part) => value?.[part], record);
	}

	/**
	 * Applies field values to a copy of the core REST record.
	 *
	 * @since 0.1.0
	 *
	 * @param {Object} record Core REST record.
	 * @param {Object} fields Supported field definitions.
	 * @param {Object} values Values indexed by editor field path.
	 * @return {Object} Updated editor record.
	 */
	function withValues(record, fields, values) {
		const next = { ...record };

		for (const [key, value] of Object.entries(values)) {
			const path = (fields[key]?.read || key).split('.');
			let target = next;

			for (const part of path.slice(0, -1)) {
				target[part] = { ...target[part] };
				target = target[part];
			}

			target[path.at(-1)] = value;
		}

		return next;
	}

	/**
	 * Compares a pair of supported field values.
	 *
	 * @since 0.1.0
	 *
	 * @param {string} key    Field path.
	 * @param {*}      first  First value.
	 * @param {*}      second Second value.
	 * @return {boolean} Whether the values match.
	 */
	function equal(key, first, second) {
		if (
			['categories', 'tags'].includes(key) &&
			Array.isArray(first) &&
			Array.isArray(second)
		) {
			return equal('', [...first].sort(), [...second].sort());
		}

		return JSON.stringify(first) === JSON.stringify(second);
	}

	/**
	 * Checks whether a core entity contains edits outside the supported field paths.
	 *
	 * @since 0.1.0
	 *
	 * @param {Object} edits  Current edits.
	 * @param {Object} saved  Current editor record.
	 * @param {Object} fields Supported field definitions.
	 * @param {string} prefix Current path for nested edits.
	 * @return {boolean} Whether the edits include unsupported values.
	 */
	function hasUnsupportedEdits(edits, saved, fields, prefix = '') {
		return Object.entries(edits).some(([name, value]) => {
			const key = prefix + name;

			if (
				fields[key] ||
				['blocks', 'selection'].includes(key) ||
				equal(key, value, saved?.[name])
			) {
				return false;
			}

			if (value && typeof value === 'object' && !Array.isArray(value)) {
				return hasUnsupportedEdits(
					value,
					saved?.[name],
					fields,
					key + '.'
				);
			}

			return true;
		});
	}

	/**
	 * Collects a patch from the current editor, including reopened concept fields.
	 *
	 * @since 0.1.0
	 *
	 * @param {Object} registry WordPress data registry.
	 * @param {Object} state    Latest server response.
	 * @param {Object} working  Server response used to open the concept, if any.
	 * @return {Object} Values and the corresponding observed live values.
	 */
	function collect(registry, state, working) {
		const store = registry.select(editor.store);
		const record = store.getCurrentPost();
		const restRecord = registry
			.select(coreData.store)
			.getEntityRecord('postType', record.type, record.id);
		const edits = store.getPostEdits();
		const stagedChanges = working?.pending?.changes ?? {};
		const changes = {};
		const base = {};

		if (
			store.hasNonPostEntityChanges() ||
			hasUnsupportedEdits(edits, record, state.fields)
		) {
			throw new Error(
				__(
					'Save or undo edits to unsupported settings or other items before saving these changes.',
					'scheduled-content-changes'
				)
			);
		}

		for (const [key, field] of Object.entries(state.fields)) {
			const stored = read(restRecord, field.read);
			const candidate =
				key === 'content' && ('content' in edits || 'blocks' in edits)
					? store.getEditedPostContent()
					: read(edits, key);
			const changed =
				candidate !== undefined && !equal(key, candidate, stored);
			const staged = Object.hasOwn(stagedChanges, key);

			if (changed || staged) {
				changes[key] = changed ? candidate : stored;
				base[key] = working ? working.live[key] : stored;
			}
		}

		if (Object.keys(stagedChanges).some((key) => !state.fields[key])) {
			throw new Error(
				__(
					'A field in this concept is unavailable. Restore its integration or discard the pending changes.',
					'scheduled-content-changes'
				)
			);
		}

		return { changes, base };
	}

	/**
	 * Builds a short description of a paused operation.
	 *
	 * @since 0.1.0
	 *
	 * @param {string} issue Server issue code.
	 * @return {string} Translated description.
	 */
	function describeIssue(issue) {
		const messages = {
			conflict: __(
				'Live edits overlap with these changes. Review them before publishing or scheduling again.',
				'scheduled-content-changes'
			),
			permission: __(
				'The person who scheduled these changes can no longer publish them. Ask an editor with publishing access to review them.',
				'scheduled-content-changes'
			),
			unpublished: __(
				'The post was taken offline before the changes could be applied.',
				'scheduled-content-changes'
			),
			invalid: __(
				'A field is no longer valid. Review these changes before scheduling again.',
				'scheduled-content-changes'
			),
			failed: __(
				'WordPress could not apply the changes. Review the concept and try again.',
				'scheduled-content-changes'
			),
		};

		return messages[issue];
	}

	/**
	 * Shows the date and time controls in a core modal.
	 *
	 * @since 0.1.0
	 *
	 * @param {Object}   props          Component properties.
	 * @param {boolean}  props.busy     Whether a request is running.
	 * @param {string}   props.initial  Initial site-local datetime.
	 * @param {string}   props.error    Validation error, if any.
	 * @param {Function} props.onClose  Closes the modal.
	 * @param {Function} props.onSubmit Schedules the selected datetime.
	 * @param {string}   props.timezone Site timezone.
	 * @param {string}   props.title    Modal title.
	 * @return {Element} Scheduling dialog.
	 */
	function ScheduleDialog({
		busy,
		initial,
		error,
		onClose,
		onSubmit,
		timezone,
		title,
	}) {
		const [day, setDay] = useState(initial.slice(0, 10));
		const [time, setTime] = useState(initial.slice(11, 16));

		return el(
			Modal,
			{
				title,
				onRequestClose: busy ? undefined : onClose,
				isDismissible: !busy,
				shouldCloseOnClickOutside: false,
			},
			el(
				'form',
				{
					onSubmit: (event) => {
						event.preventDefault();
						onSubmit(day + 'T' + time);
					},
				},
				el(
					Flex,
					{ direction: 'column', align: 'stretch', gap: 4 },
					error &&
						el(
							Notice,
							{ status: 'error', isDismissible: false },
							error
						),
					el(DatePicker, {
						currentDate: day + 'T12:00:00',
						onChange: (next) => next && setDay(next.slice(0, 10)),
					}),
					el(TextControl, {
						label: __('Time', 'scheduled-content-changes'),
						type: 'time',
						value: time,
						onChange: setTime,
						required: true,
						help: sprintf(
							/* translators: %s: The site's timezone. */
							__(
								'Site timezone: %s',
								'scheduled-content-changes'
							),
							timezone
						),
						__nextHasNoMarginBottom: true,
					}),
					el(
						Button,
						{
							variant: 'primary',
							icon: editorIcon('calendar'),
							type: 'submit',
							disabled: busy,
							isBusy: busy,
						},
						title
					)
				)
			)
		);
	}

	/**
	 * Renders the pending changes workflow for the current published item.
	 *
	 * @since 0.1.0
	 *
	 * @param {Object} props      Component properties.
	 * @param {number} props.id   Post ID.
	 * @param {string} props.type Core post type.
	 * @return {Element} Document settings controls and dialogs.
	 */
	function ChangesControls({ id, type }) {
		const registry = data.useRegistry();
		const [toolbarTarget, setToolbarTarget] = useState(null);
		useEffect(() => {
			const container = document.createElement('span');
			const place = () => {
				const button = document.querySelector('.editor-header__settings .editor-post-publish-button');
				if (button && button.previousElementSibling !== container) {
					button.parentNode.insertBefore(container, button);
				}
				setToolbarTarget(button ? container : null);
			};
			place();
			const observer = new MutationObserver(place);
			observer.observe(document.body, { childList: true, subtree: true });
			return () => { observer.disconnect(); container.remove(); };
		}, []);
		const [state, setState] = useState(null);
		const [working, setWorking] = useState(null);
		const [busy, setBusy] = useState(false);
		const [error, setError] = useState('');
		const [dialog, setDialog] = useState('');
		const [reviewed, setReviewed] = useState(false);
		const workingRef = useRef(null);
		const busyRef = useRef(false);
		const path = '/scheduled-content-changes/v1/posts/' + id;
		const { dirty, saving, modified, locked } = data.useSelect((select) => {
			const store = select(editor.store);
			return {
				dirty:
					store.isEditedPostDirty() ||
					store.hasNonPostEntityChanges(),
				saving: store.isSavingPost(),
				modified: store.getCurrentPostAttribute('modified_gmt'),
				locked: store.isPostLocked(),
			};
		}, []);

		const pending = state?.pending;
		const controls = registry.dispatch(editor.store);
		const noticeStore = registry.dispatch(notices.store);
		const core = registry.dispatch(coreData.store);

		useEffect(() => {
			let active = true;
			apiFetch({ path }).then(
				(response) => {
					if (active && !workingRef.current && !busyRef.current) {
						setState(response);
					}
				},
				(failure) => {
					if (active) {
						setError(
							failure.message ||
								__(
									'Could not load pending changes.',
									'scheduled-content-changes'
								)
						);
					}
				}
			);

			return () => {
				active = false;
			};
		}, [path, modified]);

		useEffect(() => {
			hooks.addFilter('editor.preSavePost', lock, (edits, options) => {
				if (!workingRef.current && !busyRef.current) {
					return edits;
				}

				// Explicit previews may write a core autosave revision for a published post.
				if (
					options?.isPreview &&
					options.isAutosave &&
					!edits.status &&
					!busyRef.current
				) {
					return edits;
				}

				throw new Error(
					__(
						'Use Changes in the document settings to save this version.',
						'scheduled-content-changes'
					)
				);
			});

			return () => {
				hooks.removeFilter('editor.preSavePost', lock);
				controls.unlockPostSaving(lock);
				controls.unlockPostAutosaving(lock);
				noticeStore.removeNotice(lock);

				// The Site Editor can reopen this post without reloading the page.
				const version = workingRef.current;
				if (version) {
					const store = registry.select(coreData.store);
					const record = store.getEntityRecord('postType', type, id);
					const edits = store.getEntityRecordEdits(
						'postType',
						type,
						id
					);
					core.receiveEntityRecords(
						'postType',
						type,
						withValues(record, version.fields, version.live),
						undefined,
						false,
						edits
					);
				}
			};
		}, []);

		/**
		 * Switches the current editor between the live record and concept editing.
		 *
		 * @param {Object}  response Server state.
		 * @param {string}  mode     Live, pending, or new-concept editing mode.
		 * @param {Object}  saved    Edits included in the completed action.
		 */
		const showVersion = useCallback(
			(response, mode, saved = {}) => {
				const record = registry
					.select(coreData.store)
					.getEntityRecord('postType', type, id);
				const version =
					mode === 'new-concept' ||
					(mode === 'pending' && response.pending)
						? response
						: null;
				const values = {
					...response.live,
					...version?.pending?.changes,
				};
				const next = withValues(record, response.fields, values);

				workingRef.current = version;
				setWorking(version);
				setState(response);
				setReviewed(false);

				// Keep any edits made while the request was in flight.
				core.receiveEntityRecords(
					'postType',
					type,
					next,
					undefined,
					false,
					saved
				);

				if (version) {
					controls.lockPostSaving(lock);
					controls.lockPostAutosaving(lock);
				} else {
					controls.unlockPostSaving(lock);
					controls.unlockPostAutosaving(lock);
				}
			},
			[controls, core, id, registry, type]
		);

		/**
		 * Loads the latest pending version before opening it.
		 *
		 * @param {boolean} fromNotice Whether the user opened it from the editor notice.
		 */
		const openVersion = useCallback(
			async (fromNotice = false) => {
				const store = registry.select(editor.store);
				if (
					busyRef.current ||
					store.isSavingPost() ||
					store.isPostLocked()
				) {
					return;
				}

				setError('');
				setBusy(true);
				busyRef.current = true;

				try {
					const response = await apiFetch({ path });
					if (
						store.getCurrentPostId() === id &&
						store.getCurrentPostType() === type &&
						!store.isEditedPostDirty() &&
						!store.hasNonPostEntityChanges()
					) {
						showVersion(response, 'pending');
					}
				} catch (failure) {
					const message =
						failure.message ||
						__(
							'Could not open pending changes.',
							'scheduled-content-changes'
						);
					setError(message);
					if (fromNotice) {
						noticeStore.createErrorNotice(message, {
							type: 'snackbar',
						});
					}
				} finally {
					busyRef.current = false;
					setBusy(false);
				}
			},
			[id, noticeStore, path, registry, showVersion, type]
		);

		/**
		 * Runs a pending change action using the current editor values.
		 *
		 * @param {string} action   REST action name.
		 * @param {string} datetime Site-local datetime for a schedule.
		 */
		async function submit(action, datetime = '') {
			setError('');
			setBusy(true);
			busyRef.current = true;

			try {
				const scheduleStored =
					action === 'schedule' && pending && !workingRef.current;
				const saved = scheduleStored
					? {}
					: registry.select(editor.store).getPostEdits();
				let patch = {};

				if (scheduleStored) {
					patch = {
						changes: pending.changes,
						base: Object.fromEntries(
							Object.keys(pending.changes).map((key) => [
								key,
								state.live[key],
							])
						),
					};
				} else if (!['discard', 'unschedule'].includes(action)) {
					patch = collect(registry, state, workingRef.current);
				}

				const response = await apiFetch({
					path,
					method: 'POST',
					data: {
						action,
						version: pending?.version || '',
						date: datetime,
						reviewed,
						...patch,
					},
				});

				const keepOpen =
					action !== 'discard' &&
					(Boolean(workingRef.current) ||
						(action !== 'unschedule' && !scheduleStored));
				showVersion(response, keepOpen ? 'pending' : 'live', saved);
				setDialog('');

				const messages = {
					concept: __('Concept saved.', 'scheduled-content-changes'),
					schedule: __(
						'Changes scheduled.',
						'scheduled-content-changes'
					),
					unschedule: __(
						'Changes returned to concept.',
						'scheduled-content-changes'
					),
					discard: __(
						'Pending changes discarded.',
						'scheduled-content-changes'
					),
					publish: __(
						'Changes published.',
						'scheduled-content-changes'
					),
				};

				if (response.pending?.issue) {
					noticeStore.createWarningNotice(
						describeIssue(response.pending.issue),
						{ type: 'snackbar' }
					);
				} else {
					noticeStore.createSuccessNotice(messages[action], {
						type: 'snackbar',
					});
				}
			} catch (failure) {
				setError(
					failure.message ||
						__(
							'Could not save your changes.',
							'scheduled-content-changes'
						)
				);
			} finally {
				busyRef.current = false;
				setBusy(false);
			}
		}

		/**
		 * Reloads the current live record before returning to regular editing.
		 */
		async function returnToLive() {
			setError('');
			setBusy(true);
			busyRef.current = true;

			try {
				const response = await apiFetch({ path });
				const base = type === 'page' ? 'pages' : 'posts';
				const liveRecord = await apiFetch({
					path: '/wp/v2/' + base + '/' + id + '?context=edit',
				});
				const store = registry.select(editor.store);
				if (
					!store.isEditedPostDirty() &&
					!store.hasNonPostEntityChanges()
				) {
					core.receiveEntityRecords('postType', type, liveRecord);
					showVersion(response, 'live');
				}
			} catch (failure) {
				setError(
					failure.message ||
						__(
							'Could not open the live version.',
							'scheduled-content-changes'
						)
				);
			} finally {
				busyRef.current = false;
				setBusy(false);
			}
		}

		const returnToLiveRef = useRef(returnToLive);
		returnToLiveRef.current = returnToLive;
		const blocked = busy || saving || locked;
		const viewPending = pending && !working;
		const needsReview = working && pending?.conflicts?.length > 0;
		const canStage =
			(working?.pending || dirty) && (!needsReview || reviewed);
		const scheduleTitle = pending?.scheduledAt
			? __('Update schedule', 'scheduled-content-changes')
			: actions.schedule;
		const closeDialog = () => {
			setDialog('');
			setError('');
		};
		const openDialog = (name) => {
			setError('');
			setDialog(name);
		};
		const title = __('Changes', 'scheduled-content-changes');
		const scheduled = Boolean(pending?.scheduledAt);
		const status = working && dirty
			? __('Unsaved changes', 'scheduled-content-changes')
			: scheduled
			? sprintf(
					/* translators: %s: The scheduled update date and time. */
					__('Scheduled for %s', 'scheduled-content-changes'),
					date.dateI18n(
						date.getSettings().formats.datetimeAbbreviated,
						pending.scheduledAt
					)
				)
			: pending && __('Concept saved', 'scheduled-content-changes');
		const saveConcept = state && !viewPending && (!scheduled || dirty);
		const cannotOpen = blocked || dirty;
		const cannotStage = blocked || !canStage;

		const editingPending = Boolean(working);
		const creatingConcept = editingPending && !pending;
		const hasConcept = Boolean(pending && !scheduled);
		const conceptActionDisabled =
			!editingPending && hasConcept && cannotOpen;

		useEffect(() => {
			const options = { id: lock, isDismissible: false };

			if (editingPending) {
				noticeStore.createInfoNotice(
					creatingConcept
						? __(
								'You’re creating a concept.',
								'scheduled-content-changes'
							)
						: __(
								'You’re editing pending changes.',
								'scheduled-content-changes'
							),
					{
						...options,
						actions: [{
							label: __('Return to live editor', 'scheduled-content-changes'),
							onClick: () => returnToLiveRef.current(),
							disabled: cannotOpen,
						}],
					}
				);
			} else if (hasConcept) {
				noticeStore.createInfoNotice(
					type === 'page'
						? __(
								'This page has a saved concept.',
								'scheduled-content-changes'
							)
						: __(
								'This post has a saved concept.',
								'scheduled-content-changes'
							),
					{
						...options,
						actions: [
							{
								label: __(
									'Edit concept',
									'scheduled-content-changes'
								),
								onClick: () => openVersion(true),
								disabled: conceptActionDisabled,
							},
						],
					}
				);
			} else {
				noticeStore.removeNotice(lock);
			}
		}, [
			cannotOpen,
			conceptActionDisabled,
			creatingConcept,
			editingPending,
			hasConcept,
			noticeStore,
			openVersion,
			type,
		]);

		useEffect(() => {
			if (!state || conceptToOpen?.id !== id) {
				return;
			}

			const { mode } = conceptToOpen;
			conceptToOpen = undefined;

			const url = new URL(window.location.href);
			if (url.searchParams.has('scheduled-content-changes')) {
				url.searchParams.delete('scheduled-content-changes');
				window.history.replaceState(window.history.state, '', url);
			}

			if (!blocked && mode === 'new-concept' && !pending) {
				showVersion(state, 'new-concept');
			} else if (!cannotOpen && mode === 'concept' && hasConcept) {
				showVersion(state, 'pending');
			}
		}, [blocked, cannotOpen, hasConcept, id, pending, showVersion, state]);

		return el(
			Fragment,
			null,
			toolbarTarget && state && createPortal(
				el('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
					el(DropdownMenu, {
						icon: editorIcon('file'),
						label: __('Changes actions', 'scheduled-content-changes'),
						controls: [
							...(state.canPublish && (!viewPending || !pending.conflicts.length) ? [{ title: scheduleTitle, onClick: () => openDialog('schedule'), isDisabled: viewPending ? cannotOpen : cannotStage }] : []),
							...(working && state.canPublish ? [{ title: actions.publish, onClick: () => openDialog('publish'), isDisabled: cannotStage }] : []),
							...(pending ? [{ title: actions.discard, onClick: () => openDialog('discard'), isDisabled: blocked || (viewPending && dirty) }] : []),
						],
				}),
					saveConcept && el(Button, { variant: 'secondary', size: 'compact', disabled: cannotStage || !dirty, onClick: () => submit('concept') },
						working && !scheduled ? __('Save concept', 'scheduled-content-changes') : actions.concept)
				), toolbarTarget
			),
			el(
				editor.PluginPostStatusInfo,
				{ className: 'scheduled-content-changes-settings' },
				el(
					Flex,
					{
						direction: 'column',
						align: 'stretch',
						gap: 2,
						style: { width: '100%' },
					},
					el(
						Flex,
						{ gap: 2, wrap: true, justify: 'space-between' },
						el('strong', null, title),
						status && el('span', null, status)
					),
					error &&
						!dialog &&
						el(
							Notice,
							{ status: 'error', isDismissible: false },
							error
						),
					!state && !error && el(Spinner),
					pending?.issue &&
						el(
							Notice,
							{ status: 'warning', isDismissible: false },
							describeIssue(pending.issue)
						),
					needsReview &&
						el(
							Flex,
							{ direction: 'column', align: 'stretch', gap: 2 },
							el(
								'span',
								null,
								sprintf(
									/* translators: %s: A comma-separated list of conflicting field labels. */
									__(
										'Also edited on the live version: %s.',
										'scheduled-content-changes'
									),
									pending.conflicts
										.map(
											(key) =>
												state.fields[key]?.label || key
										)
										.join(', ')
								)
							),
							el(CheckboxControl, {
								label: __(
									'I reviewed the live version and want to keep my changes.',
									'scheduled-content-changes'
								),
								checked: reviewed,
								onChange: setReviewed,
								__nextHasNoMarginBottom: true,
							})
						),
					viewPending &&
						dirty &&
						el(
							'span',
							null,
							__(
								'Save or undo your current live edits before opening the pending version.',
								'scheduled-content-changes'
							)
						),
					working &&
						dirty &&
						el(
							'span',
							null,
							__(
								'Save or undo your unsaved edits before returning to the live editor.',
								'scheduled-content-changes'
							)
						),
					el(
						Flex,
						{ justify: 'flex-start', wrap: true, gap: 2 },
						viewPending &&
							el(
								Button,
								{
									variant: 'secondary',
									size: 'compact',
									icon: editorIcon('pencil'),
									disabled: cannotOpen,
									onClick: () => openVersion(),
								},
								scheduled
									? __(
											'Edit scheduled changes',
											'scheduled-content-changes'
										)
									: __(
											'Edit concept',
											'scheduled-content-changes'
										)
							),
						saveConcept && !toolbarTarget &&
							el(
								Button,
								{
									variant: 'secondary',
									size: 'compact',
									icon: editorIcon('file'),
									disabled: cannotStage || !dirty,
									onClick: () => submit('concept'),
								},
								working && !scheduled
									? __(
											'Save concept',
											'scheduled-content-changes'
										)
									: actions.concept
							),
						!toolbarTarget && state?.canPublish &&
							(!viewPending || !pending.conflicts.length) &&
							el(
								Button,
								{
									variant: 'secondary',
									size: 'compact',
									icon: editorIcon('calendar'),
									disabled: viewPending
										? cannotOpen
										: cannotStage,
									onClick: () => openDialog('schedule'),
								},
								scheduleTitle
							),
						!toolbarTarget && working &&
							state.canPublish &&
							el(
								Button,
								{
									variant: 'tertiary',
									size: 'compact',
									disabled: cannotStage,
									onClick: () => openDialog('publish'),
								},
								actions.publish
							)
					),
					(pending || working) &&
						el(
							Flex,
							{ justify: 'flex-start', wrap: true, gap: 1 },
							scheduled &&
								!(working && dirty) &&
								el(
									Button,
									{
										variant: 'tertiary',
										size: 'compact',
										icon: editorIcon('undo'),
										disabled: cannotOpen,
										onClick: () => submit('unschedule'),
									},
									actions.unschedule
								),
							!toolbarTarget && pending &&
								el(
									Button,
									{
										variant: 'tertiary',
										size: 'compact',
											isDestructive: true,
										disabled:
											blocked || (viewPending && dirty),
										onClick: () => openDialog('discard'),
									},
									actions.discard
								)
						)
				)
			),
			dialog === 'schedule' &&
				el(ScheduleDialog, {
					title: scheduleTitle,
					initial: date.date(
						'Y-m-d\\TH:i',
						pending?.scheduledAt || new Date(Date.now() + 3600000)
					),
					timezone: state.timezone,
					busy,
					error,
					onClose: closeDialog,
					onSubmit: (when) => submit('schedule', when),
				}),
			['publish', 'discard'].includes(dialog) &&
				el(
					Modal,
					{
						title: dialog === 'discard' ? __('Discard pending changes?', 'scheduled-content-changes') : actions[dialog],
						onRequestClose: busy ? undefined : closeDialog,
						isDismissible: !busy,
						shouldCloseOnClickOutside: false,
					},
					el(
						Flex,
						{ direction: 'column', align: 'stretch', gap: 4 },
						error &&
							el(
								Notice,
								{ status: 'error', isDismissible: false },
								error
							),
						el(
							'p',
							null,
							dialog === 'publish'
								? __(
										'These changes will go live immediately.',
										'scheduled-content-changes'
									)
							: scheduled
									? __('The pending changes and their schedule will be removed. Your live content will stay as it is.', 'scheduled-content-changes')
									: __('The pending changes will be removed. Your live content will stay as it is.', 'scheduled-content-changes')
						),
						el(
							Flex,
							{ justify: 'flex-end', gap: 2, wrap: true },
						el(
							Button,
							{
								variant: 'secondary',
								disabled: busy,
								onClick: closeDialog,
							},
							__('Cancel', 'scheduled-content-changes')
						),
						el(
							Button,
							{
								variant: 'primary',
								isDestructive: dialog === 'discard',
								icon: editorIcon(
									dialog === 'discard' ? 'trash' : 'check'
								),
								disabled: busy,
								isBusy: busy,
								onClick: () => submit(dialog),
							},
							actions[dialog]
						)
						)
					)
				)
		);
	}

	/**
	 * Mounts the controls only when the editor is editing an eligible post.
	 *
	 * @since 0.1.0
	 *
	 * @return {Element|null} Pending changes controls for the current item.
	 */
	function Plugin() {
		const { id, type, status } = data.useSelect((select) => {
			const store = select(editor.store);
			return {
				id: store.getCurrentPostId(),
				type: store.getCurrentPostType(),
				status: store.getCurrentPostAttribute('status'),
			};
		}, []);

		if (!id || status !== 'publish' || !['post', 'page'].includes(type)) {
			return null;
		}

		return el(ChangesControls, { key: type + id, id, type });
	}

	plugins.registerPlugin('scheduled-content-changes', { render: Plugin });
})(window.wp);
