/**
 * Saletide admin behaviour.
 *
 * Loaded only on the Saletide screen. Nothing here runs on the storefront.
 *
 * Rendering rule: product names, SKUs and error messages come from the database
 * and are written with textContent, never innerHTML. A product legitimately
 * named `<script>` must render as text, not execute.
 */
( function ( $, config ) {
	'use strict';

	if ( ! config ) {
		return;
	}

	var i18n = config.i18n || {};
	var labels = config.labels || {};

	/* ------------------------------------------------------------------
	 * Helpers
	 * --------------------------------------------------------------- */

	/**
	 * POST to admin-ajax with the shared nonce.
	 *
	 * @param {string} action Action suffix.
	 * @param {Object} data   Payload.
	 * @return {Promise} Resolves with the data payload, rejects with a message.
	 */
	function post( action, data ) {
		var payload = $.extend( {}, data || {}, {
			action: 'saletide_' + action,
			nonce: config.nonce
		} );

		return new Promise( function ( resolve, reject ) {
			$.post( config.ajaxUrl, payload )
				.done( function ( response ) {
					if ( response && response.success ) {
						resolve( response.data || {} );
					} else {
						reject( ( response && response.data && response.data.message ) || i18n.error );
					}
				} )
				.fail( function ( xhr ) {
					var message = i18n.error;
					if ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) {
						message = xhr.responseJSON.data.message;
					}
					reject( message );
				} );
		} );
	}

	/**
	 * Create an element with text content.
	 *
	 * @param {string} tag       Tag name.
	 * @param {string} className Class attribute.
	 * @param {string} text      Text content.
	 * @return {HTMLElement} The element.
	 */
	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text && null !== text ) {
			node.textContent = String( text );
		}
		return node;
	}

	/**
	 * Format a raw decimal string with the store currency symbol.
	 *
	 * @param {string} value Decimal string.
	 * @return {string} Display string.
	 */
	function money( value ) {
		if ( '' === value || null === value || undefined === value ) {
			return '—';
		}
		return config.currency ? config.currency + value : value;
	}

	/**
	 * Replace the placeholders in a sprintf-style string.
	 *
	 * @param {string} template Template with %1$d style placeholders.
	 * @param {Array}  args     Replacements.
	 * @return {string} Result.
	 */
	function format( template, args ) {
		return String( template ).replace( /%(\d+)\$[ds]/g, function ( match, index ) {
			return args[ parseInt( index, 10 ) - 1 ];
		} );
	}

	/* ------------------------------------------------------------------
	 * New campaign form conditionals
	 * --------------------------------------------------------------- */

	var CampaignForm = {
		init: function () {
			var $form = $( '.saletide-form' );
			if ( ! $form.length ) {
				return;
			}

			$form.on( 'change', '.saletide-scope-toggle', this.toggleFilters );
			$form.on( 'change', '#saletide-operation', this.toggleAmount );

			this.toggleFilters();
			this.toggleAmount();
		},

		toggleFilters: function () {
			var filtered = 'filtered' === $( '.saletide-scope-toggle:checked' ).val();
			$( '.saletide-filters' ).prop( 'hidden', ! filtered );
		},

		toggleAmount: function () {
			var operation = $( '#saletide-operation' ).val();
			var percentage = 'percent_decrease' === operation || 'percent_increase' === operation;
			var needsAmount = 'clear_sale' !== operation;

			$( '.saletide-amount-wrap' ).prop( 'hidden', ! needsAmount );
			$( '.saletide-amount-unit' ).text( percentage ? '%' : config.currency );
		},

	};

	/* ------------------------------------------------------------------
	 * Preview table
	 * --------------------------------------------------------------- */

	var Preview = {
		page: 1,
		pages: 1,
		rows: [],

		init: function () {
			this.$table = $( '#saletide-preview' );
			if ( ! this.$table.length || ! config.campaignId ) {
				return;
			}

			this.$body = this.$table.find( 'tbody' );

			var self = this;

			$( document ).on( 'click', '.saletide-page-link', function ( event ) {
				event.preventDefault();
				self.load( parseInt( $( this ).data( 'page' ), 10 ) );
			} );

			$( '#saletide-select-all' ).on( 'change', function () {
				self.$body.find( '.saletide-row-check' ).prop( 'checked', this.checked );
			} );

			this.$body.on( 'click', '.saletide-edit-override', function () {
				var index = parseInt( $( this ).data( 'index' ), 10 );
				OverrideDialog.open( self.rows[ index ] );
			} );

			this.load( 1 );
			Summary.start();
		},

		/**
		 * Load one page of rows.
		 *
		 * @param {number} page Page number.
		 */
		load: function ( page ) {
			var self = this;

			this.page = page;
			this.renderLoading();

			post( 'preview_page', {
				campaign_id: config.campaignId,
				page: page,
				per_page: config.perPage
			} )
				.then( function ( data ) {
					self.rows = data.rows || [];
					self.pages = data.pages || 1;
					self.render();
					self.renderPagination();
				} )
				.catch( function ( message ) {
					self.renderMessage( message );
				} );
		},

		renderLoading: function () {
			this.$body.empty();

			var row = el( 'tr', 'saletide-loading-row' );
			var cell = el( 'td' );
			cell.colSpan = 11;
			cell.appendChild( el( 'span', 'spinner is-active' ) );
			cell.appendChild( document.createTextNode( ' ' + i18n.loading ) );
			row.appendChild( cell );
			this.$body.append( row );
		},

		/**
		 * Show a single-cell message.
		 *
		 * @param {string} message Text.
		 */
		renderMessage: function ( message ) {
			this.$body.empty();

			var row = el( 'tr' );
			var cell = el( 'td', 'saletide-empty', message );
			cell.colSpan = 11;
			row.appendChild( cell );
			this.$body.append( row );
		},

		render: function () {
			if ( ! this.rows.length ) {
				this.renderMessage( i18n.noRows );
				return;
			}

			this.$body.empty();

			var fragment = document.createDocumentFragment();
			var self = this;

			this.rows.forEach( function ( row, index ) {
				fragment.appendChild( self.renderRow( row, index ) );
			} );

			this.$body.append( fragment );
		},

		/**
		 * Build one table row.
		 *
		 * @param {Object} row   Row data.
		 * @param {number} index Index into this.rows.
		 * @return {HTMLElement} The tr.
		 */
		renderRow: function ( row, index ) {
			var tr = el( 'tr', 'saletide-row saletide-row--' + row.status );

			if ( row.excluded ) {
				tr.classList.add( 'saletide-row--excluded' );
			}
			if ( 'variation' === row.type ) {
				tr.classList.add( 'saletide-row--variation' );
			}

			// Checkbox.
			var cb = el( 'th', 'check-column' );
			cb.scope = 'row';
			var input = document.createElement( 'input' );
			input.type = 'checkbox';
			input.className = 'saletide-row-check';
			input.value = row.product_id;
			input.setAttribute( 'data-parent', row.parent_id );
			input.setAttribute( 'aria-label', row.name );
			cb.appendChild( input );
			tr.appendChild( cb );

			// Product.
			var nameCell = el( 'td', 'column-primary' );
			nameCell.appendChild( el( 'strong', null, 'variation' === row.type ? row.parent_name : row.name ) );

			if ( row.attributes ) {
				nameCell.appendChild( el( 'div', 'saletide-attrs', row.attributes ) );
			}

			var meta = el( 'div', 'row-actions' );
			meta.appendChild( el( 'span', null, format( i18n.idLabel, [ row.product_id ] ) ) );

			if ( row.wpml_language ) {
				meta.appendChild( document.createTextNode( ' · ' ) );
				meta.appendChild( el( 'span', null, row.wpml_language.toUpperCase() ) );
			}
			if ( row.wpml_translations > 0 ) {
				meta.appendChild( document.createTextNode( ' · ' ) );
				meta.appendChild( el( 'span', null, '↔ ' + row.wpml_translations ) );
			}
			if ( row.custom_currency ) {
				meta.appendChild( document.createTextNode( ' · ' ) );
				meta.appendChild( el( 'span', 'saletide-flag', i18n.customCurrencyFlag ) );
			}
			nameCell.appendChild( meta );
			tr.appendChild( nameCell );

			// SKU.
			tr.appendChild( el( 'td', null, row.sku || '—' ) );

			// Prices.
			tr.appendChild( el( 'td', 'saletide-num', money( row.current_regular ) ) );

			var saleCell = el( 'td', 'saletide-num', money( row.current_sale ) );
			if ( row.already_on_sale ) {
				saleCell.classList.add( 'saletide-on-sale' );
			}
			tr.appendChild( saleCell );

			tr.appendChild( el( 'td', 'saletide-num saletide-raw', row.raw_price ? row.raw_price : '—' ) );

			var finalCell = el( 'td', 'saletide-num saletide-final' );
			if ( row.clears_sale ) {
				finalCell.appendChild( el( 'em', null, i18n.saleCleared ) );
			} else {
				finalCell.appendChild( el( 'strong', null, money( row.final_price ) ) );
			}
			tr.appendChild( finalCell );

			// Effective discount.
			tr.appendChild( el( 'td', 'saletide-num', row.effective_discount ? row.effective_discount + '%' : '—' ) );

			// Rule.
			var ruleCell = el( 'td' );
			ruleCell.appendChild( el( 'span', null, row.rule_label ) );
			var sourceLabel = ( labels.ruleSources && labels.ruleSources[ row.rule_source ] ) || row.rule_source;
			ruleCell.appendChild( el( 'div', 'saletide-rule-source saletide-rule-source--' + row.rule_source, sourceLabel ) );
			tr.appendChild( ruleCell );

			// Status and warnings. When editing an applied campaign, what the
			// edit does to the row leads.
			var statusCell = el( 'td' );
			var change = row.edit_change && labels.editChanges ? labels.editChanges[ row.edit_change ] : '';
			if ( change ) {
				statusCell.appendChild( el( 'span', 'saletide-pill saletide-change--' + row.edit_change, change ) );
			}
			// "ok" adds nothing next to what the edit does; a skip or an
			// exclusion still says why.
			if ( ! change || 'ok' !== row.status ) {
				statusCell.appendChild( el( 'span', 'saletide-pill saletide-pill--' + row.status, row.status ) );
			}

			if ( row.reason ) {
				statusCell.appendChild( el( 'div', 'description', row.reason ) );
			}
			( row.warnings || [] ).forEach( function ( warning ) {
				statusCell.appendChild( el( 'div', 'description saletide-warn', warning ) );
			} );
			tr.appendChild( statusCell );

			// Override button.
			var actionCell = el( 'td' );
			var button = el( 'button', 'button button-small saletide-edit-override', row.has_override ? 'Edit' : 'Set' );
			button.type = 'button';
			button.setAttribute( 'data-index', index );
			actionCell.appendChild( button );
			tr.appendChild( actionCell );

			return tr;
		},

		renderPagination: function () {
			var $targets = $( '.saletide-pagination' );
			$targets.empty();

			if ( this.pages < 2 ) {
				return;
			}

			var self = this;
			var container = el( 'span', 'saletide-pager' );

			function link( page, text, disabled ) {
				var node = el( 'a', 'button button-small saletide-page-link', text );
				node.href = '#';
				node.setAttribute( 'data-page', page );
				if ( disabled ) {
					node.classList.add( 'disabled' );
					node.setAttribute( 'aria-disabled', 'true' );
				}
				return node;
			}

			container.appendChild( link( Math.max( 1, this.page - 1 ), '‹', 1 === this.page ) );
			container.appendChild(
				el( 'span', 'saletide-pager__text', format( i18n.pageOf, [ self.page, self.pages ] ) )
			);
			container.appendChild( link( Math.min( this.pages, this.page + 1 ), '›', this.page === this.pages ) );

			$targets.each( function () {
				this.appendChild( container.cloneNode( true ) );
			} );
		},

		/**
		 * The rows the administrator has ticked.
		 *
		 * @return {Array} Array of {product_id, parent_id}.
		 */
		selection: function () {
			var items = [];

			this.$body.find( '.saletide-row-check:checked' ).each( function () {
				items.push( {
					product_id: parseInt( this.value, 10 ),
					parent_id: parseInt( this.getAttribute( 'data-parent' ), 10 ) || 0
				} );
			} );

			return items;
		},

		reload: function () {
			this.load( this.page );
			Summary.start();
		}
	};

	/* ------------------------------------------------------------------
	 * Summary accumulation
	 * --------------------------------------------------------------- */

	var Summary = {
		token: 0,

		start: function () {
			var $panel = $( '#saletide-summary' );
			if ( ! $panel.length ) {
				return;
			}

			// Bump the token so a scan already in flight abandons its results
			// rather than overwriting the new one halfway through.
			this.token += 1;
			this.$panel = $panel;
			this.$status = $panel.find( '.saletide-summary__status' );
			this.$stats = $panel.find( '.saletide-stats' );

			this.$stats.prop( 'hidden', true );
			this.$status.text( i18n.calculating ).show();

			this.scan( 1, {}, this.token );
		},

		/**
		 * Walk pages, accumulating totals.
		 *
		 * @param {number} page        Page number.
		 * @param {Object} accumulator Running totals.
		 * @param {number} token       Scan token.
		 */
		scan: function ( page, accumulator, token ) {
			var self = this;

			post( 'preview_summary', {
				campaign_id: config.campaignId,
				page: page,
				per_page: config.perPage,
				accumulator: JSON.stringify( accumulator )
			} )
				.then( function ( data ) {
					if ( token !== self.token ) {
						return;
					}

					self.render( data.summary );

					if ( ! data.done && page < data.pages ) {
						self.$status.text( format( i18n.summaryProgress, [ page, data.pages ] ) );
						self.scan( page + 1, data.accumulator, token );
					} else {
						self.$status.hide();
					}
				} )
				.catch( function ( message ) {
					if ( token === self.token ) {
						self.$status.text( message );
					}
				} );
		},

		/**
		 * Paint the stat tiles.
		 *
		 * @param {Object} summary Finalised summary.
		 */
		render: function ( summary ) {
			this.$stats.prop( 'hidden', false );

			var moneyKeys = [ 'min_price', 'max_price' ];

			this.$stats.find( '.saletide-stat' ).each( function () {
				var key = this.getAttribute( 'data-stat' );
				var value = summary[ key ];
				var $value = $( this ).find( '.saletide-stat__value' );

				if ( undefined === value || '' === value ) {
					$value.text( '—' );
					return;
				}

				if ( -1 !== moneyKeys.indexOf( key ) ) {
					$value.text( money( value ) );
				} else if ( 'average_discount' === key ) {
					$value.text( value + '%' );
				} else {
					$value.text( value );
				}

				$( this ).toggleClass( 'saletide-stat--alert', ( 'errors' === key || 'excluded' === key ) && value > 0 );
			} );
		}
	};

	/* ------------------------------------------------------------------
	 * Override dialog
	 * --------------------------------------------------------------- */

	var OverrideDialog = {
		row: null,
		lastFocus: null,

		init: function () {
			this.$dialog = $( '#saletide-override-dialog' );
			if ( ! this.$dialog.length ) {
				return;
			}

			this.$type = $( '#saletide-dialog-type' );
			this.$error = this.$dialog.find( '.saletide-dialog__error' );

			var self = this;


			$( '#saletide-dialog-save' ).on( 'click', function () {
				self.save();
			} );
			$( '#saletide-dialog-cancel' ).on( 'click', function () {
				self.close();
			} );

			this.$dialog.on( 'keydown', function ( event ) {
				if ( 27 === event.keyCode ) {
					self.close();
				}
			} );
		},

		/**
		 * Open the dialog for a row.
		 *
		 * @param {Object} row Preview row.
		 */
		open: function ( row ) {
			if ( ! row ) {
				return;
			}

			this.row = row;
			this.lastFocus = document.activeElement;
			this.$error.text( '' );

			var subject = 'variation' === row.type
				? row.parent_name + ' — ' + ( row.attributes || row.name )
				: row.name;

			this.$dialog.find( '.saletide-dialog__subject' ).text( subject );

			var override = row.override;
			if ( override && override.excluded ) {
				this.$type.val( 'exclude' );
			} else {
				this.$type.val( 'inherit' );
			}


			this.$dialog.prop( 'hidden', false );
			this.$type.trigger( 'focus' );
		},

		close: function () {
			this.$dialog.prop( 'hidden', true );
			this.row = null;

			if ( this.lastFocus && this.lastFocus.focus ) {
				this.lastFocus.focus();
			}
		},


		save: function () {
			if ( ! this.row ) {
				return;
			}

			var self = this;

			post( 'set_override', {
				campaign_id: config.campaignId,
				product_id: this.row.product_id,
				parent_id: this.row.parent_id,
				override_type: this.$type.val(),
			} )
				.then( function ( data ) {
					self.close();
					OverrideCount.set( data.override_count );
					Preview.reload();
				} )
				.catch( function ( message ) {
					self.$error.text( message );
				} );
		}
	};

	/* ------------------------------------------------------------------
	 * Bulk actions
	 * --------------------------------------------------------------- */

	var BulkActions = {
		init: function () {
			var $apply = $( '#saletide-bulk-apply' );
			if ( ! $apply.length ) {
				return;
			}

			var self = this;

			$apply.on( 'click', function () {
				self.run();
			} );

			$( '#saletide-clear-overrides' ).on( 'click', function () {
				self.clearAll();
			} );
		},

		run: function () {
			var action = $( '#saletide-bulk-action' ).val();

			if ( ! action ) {
				return;
			}

			var items = Preview.selection();

			if ( ! items.length ) {
				window.alert( i18n.selectRows );
				return;
			}

			var payload = this.buildPayload( action );

			if ( ! payload ) {
				return;
			}

			payload.campaign_id = config.campaignId;
			payload.items = JSON.stringify( items );

			post( 'bulk_override', payload )
				.then( function ( data ) {
					OverrideCount.set( data.override_count );

					if ( data.errors && data.errors.length ) {
						window.alert( data.errors.join( '\n' ) );
					}

					Preview.reload();
				} )
				.catch( function ( message ) {
					window.alert( message );
				} );
		},

		/**
		 * Turn a bulk-action value into an override payload.
		 *
		 * @param {string} action Selected action.
		 * @return {Object|null} Payload, or null when cancelled.
		 */
		buildPayload: function ( action ) {
			if ( 'exclude' === action ) {
				return { override_type: 'exclude' };
			}

			if ( 'inherit' === action ) {
				return { override_type: 'inherit' };
			}


			return null;
		},

		clearAll: function () {
			if ( ! window.confirm( i18n.confirmClear ) ) {
				return;
			}

			post( 'clear_overrides', { campaign_id: config.campaignId } )
				.then( function ( data ) {
					OverrideCount.set( data.override_count );
					Preview.reload();
				} )
				.catch( function ( message ) {
					window.alert( message );
				} );
		}
	};

	var OverrideCount = {
		set: function ( count ) {
			var $target = $( '.saletide-override-count' );

			if ( ! $target.length ) {
				return;
			}

			$target.text( count > 0 ? format( i18n.overrideCount, [ count ] ) : '' );
		}
	};

	/* ------------------------------------------------------------------
	 * Apply
	 * --------------------------------------------------------------- */

	var Apply = {
		init: function () {
			var $button = $( '#saletide-apply' );

			if ( ! $button.length ) {
				return;
			}

			$button.on( 'click', function () {
				var $self = $( this );

				if ( $self.prop( 'disabled' ) ) {
					return;
				}

				var question = i18n.confirmApply;

				if ( ! window.confirm( question ) ) {
					return;
				}

				// Keep the server-rendered (already localized) label so a failed
				// attempt restores it verbatim, in whatever language the page loaded in.
				var originalText = $self.text();

				// Disabled immediately so a double-click cannot post twice. The
				// server also refuses the second attempt, but not making it is
				// better than relying on being told no.
				$self.prop( 'disabled', true ).text( i18n.applying );
				$( '.saletide-apply-bar__errors' ).text( '' );

				post( 'apply', {
					campaign_id: $self.data( 'campaign' ),
					token: $self.data( 'token' ),
					name: $( '#saletide-name' ).val() || ''
				} )
					.then( function ( data ) {
						window.location.href = data.redirect;
					} )
					.catch( function ( message ) {
						$( '.saletide-apply-bar__errors' ).text( message );
						$self.prop( 'disabled', false ).text( originalText );
					} );
			} );
		}
	};

	/* ------------------------------------------------------------------
	 * Progress polling
	 * --------------------------------------------------------------- */

	var Progress = {
		timer: null,

		init: function () {
			this.$rows = $( '.saletide-progress-row' );

			if ( ! this.$rows.length ) {
				return;
			}

			var self = this;

			this.timer = window.setInterval( function () {
				self.poll();
			}, 5000 );
		},

		poll: function () {
			var self = this;
			var pending = 0;

			this.$rows.each( function () {
				var $row = $( this );
				var id = $row.data( 'campaign' );

				pending += 1;

				post( 'progress', { campaign_id: id } )
					.then( function ( data ) {
						self.paint( $row, data );

						if ( data.finished ) {
							$row.addClass( 'saletide-progress-row--done' );
							$row.removeClass( 'saletide-progress-row' );
						}
					} )
					.catch( function () {
						// A transient failure is not worth interrupting for; the
						// next tick will try again.
					} );
			} );

			if ( 0 === pending && this.timer ) {
				window.clearInterval( this.timer );
			}
		},

		/**
		 * Update one row from a progress payload.
		 *
		 * @param {Object} $row Row element.
		 * @param {Object} data Progress data.
		 */
		paint: function ( $row, data ) {
			$row.find( '.saletide-progress__bar span' ).css( 'width', data.percent + '%' );
			$row.find( '.saletide-progress__bar' ).attr( 'aria-valuenow', data.percent );
			$row.find( '.saletide-progress__text' ).text(
				format( '%1$d of %2$d (%3$d%)', [ data.processed, data.total, data.percent ] )
			);

			var $pill = $row.find( '.saletide-status-cell .saletide-pill' );
			$pill.attr( 'class', 'saletide-pill saletide-pill--' + data.status ).text( data.status_label );
		}
	};

	/* ------------------------------------------------------------------
	 * Campaign actions
	 * --------------------------------------------------------------- */

	var CampaignActions = {
		init: function () {
			$( document ).on( 'click', '.saletide-rollback', this.rollback );
			$( document ).on( 'click', '.saletide-retry', this.retry );
			$( document ).on( 'click', '.saletide-cancel', this.cancel );
		},

		rollback: function () {
			var id = $( this ).data( 'campaign' );
			var $button = $( this );

			$button.prop( 'disabled', true );

			// Ask the server how many items were edited after the campaign ran,
			// so the administrator decides with the real number in front of them.
			post( 'rollback_check', { campaign_id: id } )
				.then( function ( report ) {
					var force = false;

					if ( report.conflicts > 0 ) {
						if ( ! report.can_force ) {
							window.alert(
								format(
									'%1$d item(s) were edited after this campaign ran. You do not have permission to force a rollback, so those items would be skipped.',
									[ report.conflicts ]
								)
							);
						} else if ( window.confirm( i18n.confirmForce ) ) {
							force = true;
						}
					}

					if ( ! window.confirm( i18n.confirmRollback ) ) {
						$button.prop( 'disabled', false );
						return;
					}

					return post( 'rollback', { campaign_id: id, force: force ? 1 : 0 } ).then( function ( data ) {
						window.alert( data.message );
						window.location.reload();
					} );
				} )
				.catch( function ( message ) {
					window.alert( message );
					$button.prop( 'disabled', false );
				} );
		},

		retry: function () {
			var id = $( this ).data( 'campaign' );
			var $button = $( this );

			$button.prop( 'disabled', true );

			post( 'retry', { campaign_id: id } )
				.then( function ( data ) {
					window.alert( data.message );
					window.location.reload();
				} )
				.catch( function ( message ) {
					window.alert( message );
					$button.prop( 'disabled', false );
				} );
		},

		cancel: function () {
			if ( ! window.confirm( i18n.confirmCancel ) ) {
				return;
			}

			var id = $( this ).data( 'campaign' );

			post( 'cancel', { campaign_id: id } )
				.then( function ( data ) {
					window.alert( data.message );
					window.location.reload();
				} )
				.catch( function ( message ) {
					window.alert( message );
				} );
		}
	};

	/* ------------------------------------------------------------------
	 * Self test
	 * --------------------------------------------------------------- */

	var SelfTest = {
		init: function () {
			var $button = $( '#saletide-run-self-test' );

			if ( ! $button.length ) {
				return;
			}

			$button.on( 'click', function () {
				var $results = $( '#saletide-self-test-results' );

				$button.prop( 'disabled', true );
				$results.empty().append( el( 'p', null, i18n.loading ) );

				post( 'self_test', {} )
					.then( function ( data ) {
						$results.empty();

						var list = el( 'ul', 'saletide-checks' );

						( data.checks || [] ).forEach( function ( check ) {
							var item = el( 'li', 'saletide-check saletide-check--' + check.status );
							item.appendChild( el( 'span', 'saletide-check__icon', '' ) );
							item.appendChild( el( 'strong', null, check.label ) );
							item.appendChild( el( 'span', 'saletide-check__detail', check.detail ) );
							list.appendChild( item );
						} );

						$results.append( list );
					} )
					.catch( function ( message ) {
						$results.empty().append( el( 'div', 'notice notice-error inline', message ) );
					} )
					.finally( function () {
						$button.prop( 'disabled', false );
					} );
			} );
		}
	};

	/* ------------------------------------------------------------------
	 * Boot
	 * --------------------------------------------------------------- */

	$( function () {
		CampaignForm.init();
		OverrideDialog.init();
		Preview.init();
		BulkActions.init();
		Apply.init();
		Progress.init();
		CampaignActions.init();
		SelfTest.init();
	} );
} )( window.jQuery, window.saletide );
