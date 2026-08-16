( function () {
	'use strict';

	var config = window.PPM_CONFIG || {};
	var i18n = config.i18n || {};
	function __( key ) {
		return Object.prototype.hasOwnProperty.call( i18n, key ) ? i18n[ key ] : key;
	}
	function sprintf( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( template ).replace( /%%/g, function () { return '\0'; } ).replace( /%(?:(\d+)\$)?([sd])/g, function ( match, pos ) {
			var v = undefined !== pos ? args[ Number( pos ) - 1 ] : args[ i++ ];
			return undefined === v || null === v ? '' : String( v );
		} ).replace( /\0/g, '%' );
	}
	var root = document.getElementById( 'ppm-root' );

	if ( ! root ) {
		return;
	}

	var state = {
		filters: {
			hours: 24,
			group: 'url',
			order: 'worst_ms',
			context: 'frontend',
			audience: 'human',
			object_type: '',
			category_id: 0,
			min_ms: 0,
			limit: 50,
			component: ''
		},
		filterOptions: {
			object_types: [],
			categories: []
		},
		summary: null,
		rows: [],
		timeseries: { step: 3600, points: [] },
		culprits: { total_ms: 0, hits: 0, known_ms: 0, unexplained_ms: 0, legacy_ms: 0, rows: [] },
		settings: config.settings || {},
		loader: config.loader || {},
		deep: !! config.deep,
		expandedKey: null,
		requests: [],
		requestsLoading: false,
		detail: null,
		detailLoading: false,
		activeTab: 'monitor',
		compareLoading: false,
		compare: null,
		compareDays: 7,
		compareDimension: 'url',
		busy: false,
		error: '',
		notice: ''
	};

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );

		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( key ) {
				var value = attrs[ key ];
				if ( null === value || false === value || undefined === value ) {
					return;
				}
				if ( 'class' === key ) {
					node.className = value;
				} else if ( 'text' === key ) {
					node.textContent = String( value );
				} else if ( 0 === key.indexOf( 'on' ) && typeof value === 'function' ) {
					node.addEventListener( key.slice( 2 ).toLowerCase(), value );
				} else {
					node.setAttribute( key, String( value ) );
				}
			} );
		}

		( children || [] ).forEach( function ( child ) {
			if ( null === child || undefined === child || false === child ) {
				return;
			}
			node.appendChild( typeof child === 'string' ? document.createTextNode( child ) : child );
		} );

		return node;
	}

	function ms( value ) {
		var number = Number( value ) || 0;
		if ( number >= 1000 ) {
			return ( number / 1000 ).toFixed( number >= 10000 ? 1 : 2 ) + ' ' + __( 'unitS' );
		}
		return Math.round( number ) + ' ' + __( 'unitMs' );
	}

	function kb( value ) {
		var number = Number( value ) || 0;
		if ( number >= 1024 ) {
			return ( number / 1024 ).toFixed( 1 ) + ' ' + __( 'unitMB' );
		}
		return number + ' ' + __( 'unitKB' );
	}

	function absoluteUrl( pathOrUrl ) {
		try {
			return new URL( pathOrUrl || '/', config.siteUrl || window.location.origin ).href;
		} catch ( error ) {
			return config.siteUrl || '/';
		}
	}

	function severity( value ) {
		var number = Number( value ) || 0;
		if ( number >= 3000 ) {
			return 'ppm-bad';
		}
		if ( number >= 1500 ) {
			return 'ppm-warn';
		}
		return 'ppm-ok';
	}

	function localTime( utcString ) {
		if ( ! utcString ) {
			return __( 'emDash' );
		}
		var iso = String( utcString ).replace( ' ', 'T' ) + 'Z';
		var date = new Date( iso );
		if ( isNaN( date.getTime() ) ) {
			return String( utcString );
		}
		var offset = Number( config.gmtOffset || 0 );
		var shifted = new Date( date.getTime() + offset * 3600 * 1000 );
		return shifted.toISOString().replace( 'T', ' ' ).slice( 0, 19 );
	}

	function api( path, options ) {
		var settings = options || {};
		var url = ( config.restUrl || '' ) + path;

		return window.fetch( url, {
			method: settings.method || 'GET',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce || ''
			},
			body: settings.body ? JSON.stringify( settings.body ) : undefined
		} ).then( function ( response ) {
			return response.json().then( function ( payload ) {
				if ( ! response.ok ) {
					throw new Error( ( payload && payload.message ) || __( 'requestError' ) );
				}
				return payload;
			} );
		} );
	}

	function queryString( extra ) {
		var params = Object.assign( {}, state.filters, extra || {} );
		return Object.keys( params )
			.map( function ( key ) {
				return encodeURIComponent( key ) + '=' + encodeURIComponent( params[ key ] );
			} )
			.join( '&' );
	}

	var autoRefreshTimer = null;

	function syncAutoRefresh() {
		if ( autoRefreshTimer ) {
			window.clearInterval( autoRefreshTimer );
			autoRefreshTimer = null;
		}
		if ( 'monitor' !== state.activeTab ) {
			return;
		}
		autoRefreshTimer = window.setInterval( function () {
			if ( 'monitor' === state.activeTab && ! state.busy && document.visibilityState !== 'hidden' ) {
				loadOverview( { silent: true } );
			}
		}, 45000 );
	}

	function loadOverview( options ) {
		var silent = !!( options && options.silent );
		if ( ! silent ) {
			state.busy = true;
			state.error = '';
			render();
		}

		return api( 'overview?' + queryString() )
			.then( function ( payload ) {
				state.summary = payload.summary;
				state.rows = payload.rows || [];
				state.timeseries = payload.timeseries || { step: 3600, points: [] };
				state.culprits = payload.culprits || { total_ms: 0, hits: 0, rows: [] };
				state.filterOptions = payload.filters || { object_types: [], categories: [] };
				state.settings = payload.settings || state.settings;
				state.loader = payload.loader || state.loader;
			} )
			.catch( function ( error ) {
				if ( ! silent ) {
					state.error = error.message;
				}
			} )
			.then( function () {
				state.busy = false;
				render();
				syncAutoRefresh();

				// Keep an open group in sync: overview alone does not refresh nested requests.
				if ( ! silent && state.expandedKey ) {
					var stillVisible = state.rows.some( function ( row ) {
						return row.group_key === state.expandedKey;
					} );
					if ( stillVisible ) {
						return loadRequests( state.expandedKey );
					}
					state.expandedKey = null;
					state.requests = [];
					state.detail = null;
					render();
				}
			} );
	}

	function loadRequests( groupKey ) {
		state.requestsLoading = true;
		state.requests = [];
		render();

		return api( 'requests?' + queryString( { group_key: groupKey } ) )
			.then( function ( payload ) {
				state.requests = payload.rows || [];
			} )
			.catch( function ( error ) {
				state.error = error.message;
			} )
			.then( function () {
				state.requestsLoading = false;
				render();
				// Rows arrive slowest first, so the worst case is what to explain.
				if ( state.requests.length ) {
					loadDetail( state.requests[ 0 ].id );
				}
			} );
	}

	function loadDetail( id ) {
		state.detailLoading = true;
		state.detail = null;
		render();

		return api( 'request/' + id )
			.then( function ( payload ) {
				state.detail = payload;
			} )
			.catch( function ( error ) {
				state.error = error.message;
			} )
			.then( function () {
				state.detailLoading = false;
				render();
			} );
	}

	function toggleRow( row ) {
		if ( state.expandedKey === row.group_key ) {
			state.expandedKey = null;
			state.requests = [];
			state.detail = null;
			render();
			return;
		}
		state.expandedKey = row.group_key;
		state.detail = null;
		loadRequests( row.group_key );
	}

	function toggleDeep( enable ) {
		api( 'deep', { method: 'POST', body: { enable: enable } } )
			.then( function ( payload ) {
				state.deep = !! payload.enabled;
				state.notice = enable ? __( 'deepEnabled' ) : __( 'deepDisabled' );
				render();
			} )
			.catch( function ( error ) {
				state.error = error.message;
				render();
			} );
	}

	function toggleLoader( install ) {
		api( 'loader', { method: 'POST', body: { install: install } } )
			.then( function ( payload ) {
				state.loader = payload.loader || state.loader;
				state.notice = install ? __( 'loaderInstalled' ) : __( 'loaderRemoved' );
				render();
			} )
			.catch( function ( error ) {
				state.error = error.message;
				render();
			} );
	}

	function purge( scope ) {
		var question = 'all' === scope
			? __( 'purgeAllConfirm' )
			: __( 'purgeOldConfirm' );
		if ( ! window.confirm( question ) ) {
			return;
		}

		api( 'purge', { method: 'POST', body: { scope: scope } } )
			.then( function ( payload ) {
				state.notice = sprintf( __( 'purgedRecords' ), payload.deleted );
				state.expandedKey = null;
				state.detail = null;
				loadOverview();
			} )
			.catch( function ( error ) {
				state.error = error.message;
				render();
			} );
	}

	function saveSettings( patch ) {
		api( 'settings', { method: 'POST', body: { settings: patch } } )
			.then( function ( payload ) {
				state.settings = payload.settings;
				state.notice = __( 'settingsSaved' );
				render();
			} )
			.catch( function ( error ) {
				state.error = error.message;
				render();
			} );
	}

	function loadCompare() {
		state.compareLoading = true;
		state.error = '';
		render();

		return api( 'compare?' + queryString( {
			days: state.compareDays,
			dimension: state.compareDimension,
			limit: 50
		} ) )
			.then( function ( payload ) {
				state.compare = payload;
			} )
			.catch( function ( error ) {
				state.error = error.message;
			} )
			.then( function () {
				state.compareLoading = false;
				render();
			} );
	}

	function downloadExport( format ) {
		state.busy = true;
		state.error = '';
		render();

		return api( 'export?' + queryString( { format: format, limit: 100 } ) )
			.then( function ( payload ) {
				var blob = new window.Blob( [ payload.content || '' ], { type: payload.mime || 'text/plain' } );
				var url = window.URL.createObjectURL( blob );
				var link = document.createElement( 'a' );
				link.href = url;
				link.download = payload.filename || ( 'ppm-report.' + format );
				document.body.appendChild( link );
				link.click();
				link.remove();
				window.URL.revokeObjectURL( url );
				state.notice = __( 'exportReady' );
			} )
			.catch( function ( error ) {
				state.error = error.message;
			} )
			.then( function () {
				state.busy = false;
				render();
			} );
	}

	function testAlerts() {
		state.busy = true;
		state.error = '';
		render();

		return api( 'alerts/test', { method: 'POST', body: {} } )
			.then( function ( payload ) {
				if ( payload.skipped === 'below_threshold' ) {
					state.notice = __( 'alertTestBelow' );
				} else if ( payload.skipped === 'no_channels' ) {
					state.notice = __( 'alertTestNoChannels' );
				} else if ( payload.triggered ) {
					state.notice = __( 'alertTestSent' );
				} else {
					state.notice = __( 'alertTestDone' );
				}
			} )
			.catch( function ( error ) {
				state.error = error.message;
			} )
			.then( function () {
				state.busy = false;
				render();
			} );
	}

	function setTab( tab ) {
		state.activeTab = tab;
		state.error = '';
		if ( 'compare' === tab && ! state.compare && ! state.compareLoading ) {
			loadCompare();
			syncAutoRefresh();
			return;
		}
		render();
		syncAutoRefresh();
	}

	function renderTabs() {
		var tabs = [
			{ id: 'monitor', label: __( 'tabMonitor' ) },
			{ id: 'compare', label: __( 'tabCompare' ) },
			{ id: 'settings', label: __( 'tabSettings' ) }
		];

		return el( 'nav', { class: 'nav-tab-wrapper ppm-tabs', 'aria-label': 'PageQual Perf' }, tabs.map( function ( tab ) {
			return el( 'a', {
				href: '#',
				class: 'nav-tab' + ( state.activeTab === tab.id ? ' nav-tab-active' : '' ),
				text: tab.label,
				onclick: function ( event ) {
					event.preventDefault();
					setTab( tab.id );
				}
			} );
		} ) );
	}

	function selectControl( label, value, options, onChange ) {
		var select = el( 'select', { onchange: function ( event ) {
			onChange( event.target.value );
		} } );

		options.forEach( function ( option ) {
			select.appendChild( el( 'option', {
				value: option.value,
				text: option.label,
				selected: String( option.value ) === String( value )
			} ) );
		} );

		return el( 'label', { class: 'ppm-control' }, [ el( 'span', { text: label } ), select ] );
	}

	function renderToolbar() {
		var filters = state.filters;
		var typeOptions = [ { value: '', label: __( 'allTypes' ) } ].concat( state.filterOptions.object_types || [] );
		var categoryOptions = [ { value: 0, label: __( 'allCategories' ) } ].concat(
			( state.filterOptions.categories || [] ).map( function ( item ) {
				return { value: item.value, label: item.label };
			} )
		);

		function applyFilter( mutate ) {
			mutate();
			state.expandedKey = null;
			loadOverview();
		}

		return el( 'div', { class: 'ppm-toolbar' }, [
			selectControl( __( 'window' ), filters.hours, [
				{ value: 1, label: __( 'hour1' ) },
				{ value: 6, label: __( 'hours6' ) },
				{ value: 24, label: __( 'hours24' ) },
				{ value: 72, label: __( 'days3' ) },
				{ value: 168, label: __( 'days7' ) }
			], function ( value ) {
				applyFilter( function () {
					filters.hours = Number( value );
				} );
			} ),
			selectControl( __( 'audience' ), filters.audience, [
				{ value: 'human', label: __( 'humans' ) },
				{ value: 'bot', label: __( 'bots' ) },
				{ value: '', label: __( 'all' ) }
			], function ( value ) {
				applyFilter( function () {
					filters.audience = value;
				} );
			} ),
			selectControl( __( 'objectType' ), filters.object_type, typeOptions, function ( value ) {
				applyFilter( function () {
					filters.object_type = value;
				} );
			} ),
			selectControl( __( 'category' ), filters.category_id, categoryOptions, function ( value ) {
				applyFilter( function () {
					filters.category_id = Number( value ) || 0;
				} );
			} ),
			selectControl( __( 'grouping' ), filters.group, [
				{ value: 'url', label: __( 'groupByUrl' ) },
				{ value: 'path', label: __( 'groupByPath' ) }
			], function ( value ) {
				applyFilter( function () {
					filters.group = value;
				} );
			} ),
			selectControl( __( 'requestType' ), filters.context, [
				{ value: 'frontend', label: __( 'frontend' ) },
				{ value: '', label: __( 'all' ) },
				{ value: 'admin', label: __( 'admin' ) },
				{ value: 'ajax', label: __( 'ajax' ) },
				{ value: 'rest', label: __( 'rest' ) },
				{ value: 'cron', label: __( 'cron' ) }
			], function ( value ) {
				applyFilter( function () {
					filters.context = value;
				} );
			} ),
			selectControl( __( 'sorting' ), filters.order, [
				{ value: 'worst_ms', label: __( 'sortWorst' ) },
				{ value: 'avg_ms', label: __( 'sortAvg' ) },
				{ value: 'hits', label: __( 'sortHits' ) },
				{ value: 'last_seen', label: __( 'sortFresh' ) }
			], function ( value ) {
				filters.order = value;
				loadOverview();
			} ),
			el( 'button', {
				class: 'button',
				text: state.busy ? __( 'refreshing' ) : __( 'refresh' ),
				disabled: state.busy,
				onclick: function () {
					loadOverview();
				}
			} ),
			el( 'button', {
				class: state.deep ? 'button button-primary' : 'button',
				text: state.deep ? __( 'disableDeep' ) : __( 'enableDeep' ),
				onclick: function () {
					toggleDeep( ! state.deep );
				}
			} ),
			el( 'button', {
				class: 'button',
				text: __( 'exportHtml' ),
				disabled: state.busy,
				onclick: function () {
					downloadExport( 'html' );
				}
			} ),
			el( 'button', {
				class: 'button',
				text: __( 'exportCsv' ),
				disabled: state.busy,
				onclick: function () {
					downloadExport( 'csv' );
				}
			} ),
			el( 'button', {
				class: 'button',
				text: __( 'exportJson' ),
				disabled: state.busy,
				onclick: function () {
					downloadExport( 'json' );
				}
			} )
		] );
	}

	function card( label, value, tone ) {
		return el( 'div', { class: 'ppm-card' + ( tone ? ' ' + tone : '' ) }, [
			el( 'span', { class: 'ppm-card-label', text: label } ),
			el( 'strong', { class: 'ppm-card-value', text: value } )
		] );
	}

	function svgEl( tag, attrs, children ) {
		var node = document.createElementNS( 'http://www.w3.org/2000/svg', tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( key ) {
				if ( null === attrs[ key ] || undefined === attrs[ key ] ) {
					return;
				}
				node.setAttribute( key, String( attrs[ key ] ) );
			} );
		}
		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( child );
			}
		} );
		return node;
	}

	function renderTrendChart() {
		var series = state.timeseries || {};
		var points = series.points || [];
		var tip = el( 'div', { class: 'ppm-chart-tip', hidden: true } );
		var wrap = el( 'div', { class: 'ppm-chart-wrap' }, [
			el( 'div', { class: 'ppm-chart-head' }, [
				el( 'h2', { text: __( 'chartTitle' ) } ),
				el( 'span', { class: 'ppm-muted', text: __( 'chartAutoRefresh' ) } )
			] )
		] );

		if ( ! points.length ) {
			wrap.appendChild( el( 'p', { class: 'ppm-muted', text: __( 'chartEmpty' ) } ) );
			return wrap;
		}

		var width = 920;
		var height = 220;
		var padL = 48;
		var padR = 48;
		var padT = 16;
		var padB = 28;
		var plotW = width - padL - padR;
		var plotH = height - padT - padB;

		var maxMs = 0;
		var maxHits = 0;
		points.forEach( function ( p ) {
			maxMs = Math.max( maxMs, p.p95_ms || 0, p.avg_ms || 0, p.worst_ms || 0 );
			maxHits = Math.max( maxHits, p.hits || 0 );
		} );
		maxMs = Math.max( maxMs, 1 );
		maxHits = Math.max( maxHits, 1 );

		function xAt( i ) {
			if ( points.length === 1 ) {
				return padL + plotW / 2;
			}
			return padL + ( i / ( points.length - 1 ) ) * plotW;
		}
		function yMs( v ) {
			return padT + plotH - ( ( Number( v ) || 0 ) / maxMs ) * plotH;
		}
		function yHits( v ) {
			return padT + plotH - ( ( Number( v ) || 0 ) / maxHits ) * plotH;
		}
		function linePath( key ) {
			return points.map( function ( p, i ) {
				return ( i ? 'L' : 'M' ) + xAt( i ).toFixed( 1 ) + ' ' + yMs( p[ key ] ).toFixed( 1 );
			} ).join( ' ' );
		}

		var barW = Math.max( 2, Math.min( 14, plotW / Math.max( points.length, 1 ) * 0.55 ) );
		var bars = points.map( function ( p, i ) {
			var h = plotH - ( yHits( p.hits ) - padT );
			return svgEl( 'rect', {
				class: 'ppm-chart-hits',
				x: ( xAt( i ) - barW / 2 ).toFixed( 1 ),
				y: yHits( p.hits ).toFixed( 1 ),
				width: barW.toFixed( 1 ),
				height: Math.max( 0, h ).toFixed( 1 )
			} );
		} );

		var grid = [];
		for ( var g = 0; g <= 4; g++ ) {
			var gy = padT + ( plotH * g / 4 );
			var msLabel = Math.round( maxMs * ( 1 - g / 4 ) );
			grid.push( svgEl( 'line', {
				class: 'ppm-chart-grid',
				x1: padL,
				x2: width - padR,
				y1: gy.toFixed( 1 ),
				y2: gy.toFixed( 1 )
			} ) );
			grid.push( svgEl( 'text', {
				class: 'ppm-chart-axis',
				x: padL - 8,
				y: ( gy + 3 ).toFixed( 1 ),
				'text-anchor': 'end'
			}, [ document.createTextNode( String( msLabel ) ) ] ) );
		}

		var xLabels = [];
		var labelEvery = Math.max( 1, Math.ceil( points.length / 6 ) );
		points.forEach( function ( p, i ) {
			if ( i % labelEvery !== 0 && i !== points.length - 1 ) {
				return;
			}
			xLabels.push( svgEl( 'text', {
				class: 'ppm-chart-axis',
				x: xAt( i ).toFixed( 1 ),
				y: height - 8,
				'text-anchor': 'middle'
			}, [ document.createTextNode( localTime( p.bucket ).slice( 5, 16 ) ) ] ) );
		} );

		var guide = svgEl( 'line', {
			class: 'ppm-chart-guide',
			x1: padL,
			x2: padL,
			y1: padT,
			y2: padT + plotH,
			visibility: 'hidden'
		} );
		var dotWorst = svgEl( 'circle', { class: 'ppm-chart-dot ppm-chart-worst', r: 4, visibility: 'hidden' } );
		var dotP95 = svgEl( 'circle', { class: 'ppm-chart-dot ppm-chart-p95', r: 4, visibility: 'hidden' } );
		var dotAvg = svgEl( 'circle', { class: 'ppm-chart-dot ppm-chart-avg', r: 4, visibility: 'hidden' } );
		var hitLayer = svgEl( 'rect', {
			class: 'ppm-chart-hitlayer',
			x: padL,
			y: padT,
			width: plotW,
			height: plotH,
			fill: 'transparent'
		} );

		var svg = svgEl( 'svg', {
			class: 'ppm-chart-svg',
			viewBox: '0 0 ' + width + ' ' + height,
			role: 'img',
			'aria-label': __( 'chartTitle' )
		}, grid.concat( bars ).concat( [
			svgEl( 'path', { class: 'ppm-chart-line ppm-chart-worst', d: linePath( 'worst_ms' ), fill: 'none' } ),
			svgEl( 'path', { class: 'ppm-chart-line ppm-chart-p95', d: linePath( 'p95_ms' ), fill: 'none' } ),
			svgEl( 'path', { class: 'ppm-chart-line ppm-chart-avg', d: linePath( 'avg_ms' ), fill: 'none' } ),
			svgEl( 'text', {
				class: 'ppm-chart-axis',
				x: width - padR + 8,
				y: padT + 10,
				'text-anchor': 'start'
			}, [ document.createTextNode( __( 'chartHitsAxis' ) ) ] ),
			guide,
			dotWorst,
			dotP95,
			dotAvg,
			hitLayer
		] ).concat( xLabels ) );

		function nearestIndex( svgX ) {
			var best = 0;
			var bestDist = Infinity;
			for ( var i = 0; i < points.length; i++ ) {
				var d = Math.abs( xAt( i ) - svgX );
				if ( d < bestDist ) {
					bestDist = d;
					best = i;
				}
			}
			return best;
		}

		function pointerToSvgX( event ) {
			var ctm = svg.getScreenCTM();
			if ( ! ctm ) {
				return padL;
			}
			var pt = svg.createSVGPoint();
			pt.x = event.clientX;
			pt.y = event.clientY;
			return pt.matrixTransform( ctm.inverse() ).x;
		}

		function hideHover() {
			guide.setAttribute( 'visibility', 'hidden' );
			dotWorst.setAttribute( 'visibility', 'hidden' );
			dotP95.setAttribute( 'visibility', 'hidden' );
			dotAvg.setAttribute( 'visibility', 'hidden' );
			tip.hidden = true;
			bars.forEach( function ( bar ) {
				bar.classList.remove( 'is-active' );
			} );
		}

		function showHover( event ) {
			var svgX = pointerToSvgX( event );
			if ( svgX < padL || svgX > width - padR ) {
				hideHover();
				return;
			}
			var i = nearestIndex( svgX );
			var p = points[ i ];
			var x = xAt( i );

			guide.setAttribute( 'x1', x.toFixed( 1 ) );
			guide.setAttribute( 'x2', x.toFixed( 1 ) );
			guide.setAttribute( 'visibility', 'visible' );

			dotWorst.setAttribute( 'cx', x.toFixed( 1 ) );
			dotWorst.setAttribute( 'cy', yMs( p.worst_ms ).toFixed( 1 ) );
			dotWorst.setAttribute( 'visibility', 'visible' );

			dotP95.setAttribute( 'cx', x.toFixed( 1 ) );
			dotP95.setAttribute( 'cy', yMs( p.p95_ms ).toFixed( 1 ) );
			dotP95.setAttribute( 'visibility', 'visible' );

			dotAvg.setAttribute( 'cx', x.toFixed( 1 ) );
			dotAvg.setAttribute( 'cy', yMs( p.avg_ms ).toFixed( 1 ) );
			dotAvg.setAttribute( 'visibility', 'visible' );

			bars.forEach( function ( bar, bi ) {
				if ( bi === i ) {
					bar.classList.add( 'is-active' );
				} else {
					bar.classList.remove( 'is-active' );
				}
			} );

			tip.hidden = false;
			tip.textContent = [
				localTime( p.bucket ).slice( 0, 16 ),
				__( 'chartHits' ) + ': ' + p.hits,
				__( 'chartWorst' ) + ': ' + ms( p.worst_ms ),
				__( 'chartP95' ) + ': ' + ms( p.p95_ms ),
				__( 'chartAvg' ) + ': ' + ms( p.avg_ms )
			].join( ' · ' );

			var wrapRect = wrap.getBoundingClientRect();
			var left = event.clientX - wrapRect.left + 12;
			var top = event.clientY - wrapRect.top + 12;
			if ( left + tip.offsetWidth > wrapRect.width - 8 ) {
				left = Math.max( 8, event.clientX - wrapRect.left - tip.offsetWidth - 12 );
			}
			if ( top + tip.offsetHeight > wrapRect.height - 8 ) {
				top = Math.max( 8, event.clientY - wrapRect.top - tip.offsetHeight - 12 );
			}
			tip.style.left = left + 'px';
			tip.style.top = top + 'px';
		}

		hitLayer.addEventListener( 'mousemove', showHover );
		hitLayer.addEventListener( 'mouseleave', hideHover );
		svg.addEventListener( 'mouseleave', hideHover );

		wrap.appendChild( svg );
		wrap.appendChild( tip );
		wrap.appendChild( el( 'div', { class: 'ppm-chart-legend' }, [
			el( 'span', { class: 'ppm-leg ppm-leg-hits', text: __( 'chartHits' ) } ),
			el( 'span', { class: 'ppm-leg ppm-leg-worst', text: __( 'chartWorst' ) } ),
			el( 'span', { class: 'ppm-leg ppm-leg-p95', text: __( 'chartP95' ) } ),
			el( 'span', { class: 'ppm-leg ppm-leg-avg', text: __( 'chartAvg' ) } )
		] ) );

		return wrap;
	}

	function kindLabel( kind ) {
		var map = {
			http: 'kindHttp',
			sql: 'kindSql',
			php: 'kindPhp',
			core: 'kindCore',
			unknown: 'kindUnknown',
			unexplained: 'kindUnexplained',
			mixed: 'kindMixed',
			'mu-plugin': 'kindMuPlugin',
			plugin: 'kindPlugin',
			theme: 'kindTheme',
			code: 'kindCode',
			other: 'kindOther'
		};
		return __( map[ kind ] || 'kindCode' );
	}

	function attrSources( row ) {
		var parts = [];
		if ( Number( row.http_ms ) > 0 ) {
			parts.push( __( 'kindHttp' ) + ' ' + ms( row.http_ms ) );
		}
		if ( Number( row.sql_ms ) > 0 ) {
			parts.push( __( 'kindSql' ) + ' ' + ms( row.sql_ms ) );
		}
		if ( Number( row.hooks_ms ) > 0 ) {
			parts.push( __( 'culpritsHooks' ) + ' ' + ms( row.hooks_ms ) );
		}
		if ( Number( row.php_ms ) > 0 ) {
			parts.push( __( 'kindPhp' ) + ' ' + ms( row.php_ms ) );
		}
		return parts.join( ' · ' );
	}

	function coverageBar( known, unexplained, legacy, total ) {
		var t = Math.max( Number( total ) || 0, 1 );
		var k = Math.max( 0, Number( known ) || 0 );
		var u = Math.max( 0, Number( unexplained ) || 0 );
		var l = Math.max( 0, Number( legacy ) || 0 );
		var bar = el( 'div', { class: 'ppm-cover' }, [
			k ? el( 'span', { class: 'ppm-cover-known', style: 'width:' + ( ( k / t ) * 100 ).toFixed( 2 ) + '%' } ) : null,
			u ? el( 'span', { class: 'ppm-cover-unexplained', style: 'width:' + ( ( u / t ) * 100 ).toFixed( 2 ) + '%' } ) : null,
			l ? el( 'span', { class: 'ppm-cover-legacy', style: 'width:' + ( ( l / t ) * 100 ).toFixed( 2 ) + '%' } ) : null
		] );
		var caption = el( 'p', {
			class: 'ppm-muted ppm-cover-caption',
			text: sprintf( __( 'culpritsCoverage' ), ms( k ), ms( u ) )
		} );
		return el( 'div', { class: 'ppm-cover-wrap' }, [ bar, caption ] );
	}

	function renderAttrRows( rows, options ) {
		options = options || {};
		var active = options.active || '';
		var clickable = !! options.clickable;
		var maxTotal = rows.reduce( function ( max, row ) {
			return Math.max( max, Number( row.total_ms || row.ms ) || 0 );
		}, 1 );
		var list = el( 'div', { class: 'ppm-culprits-list' } );

		rows.forEach( function ( row ) {
			var total = Number( row.total_ms || row.ms ) || 0;
			var share = Number( row.share );
			if ( ! share && options.totalMs ) {
				share = options.totalMs > 0 ? ( total / options.totalMs ) * 100 : 0;
			}
			if ( ! isFinite( share ) ) {
				share = 0;
			}
			var width = Math.max( 2, Math.round( ( total / maxTotal ) * 100 ) );
			var isActive = active === row.component;
			var sources = attrSources( row );
			var children = [
				el( 'div', { class: 'ppm-culprit-meta' }, [
					el( 'span', { class: 'ppm-culprit-name', text: row.component } ),
					el( 'span', { class: 'ppm-pill ppm-pill-kind ppm-kind-' + ( row.kind || 'code' ), text: kindLabel( row.kind ) } )
				] ),
				el( 'div', { class: 'ppm-culprit-bar-col' }, [
					el( 'div', { class: 'ppm-culprit-bar-track' }, [
						el( 'div', {
							class: 'ppm-culprit-bar ppm-kind-bar-' + ( row.kind || 'code' ) + ( 'unexplained' === row.kind ? '' : ' ' + severity( row.avg_ms || total ) ),
							style: 'width:' + width + '%'
						} )
					] ),
					sources ? el( 'div', { class: 'ppm-muted ppm-culprit-src', text: sources } ) : null
				] ),
				el( 'div', { class: 'ppm-culprit-stats' }, [
					el( 'span', { text: ms( total ) } ),
					el( 'span', { class: 'ppm-muted', text: share.toFixed( 1 ) + '%' } ),
					undefined !== row.hits ? el( 'span', { class: 'ppm-muted', text: row.hits + ' · ' + ms( row.avg_ms ) } ) : null
				] )
			];

			var node;
			if ( clickable ) {
				node = el( 'button', {
					type: 'button',
					class: 'ppm-culprit' + ( isActive ? ' is-active' : '' ),
					title: row.component,
					onclick: function () {
						setComponentFilter( isActive ? '' : row.component );
					}
				}, children );
			} else {
				node = el( 'div', { class: 'ppm-culprit ppm-culprit-static' }, children );
			}
			list.appendChild( node );
		} );

		return list;
	}

	function setComponentFilter( component ) {
		state.filters.component = component || '';
		state.expandedKey = null;
		state.requests = [];
		state.detail = null;
		loadOverview();
	}

	function renderCulprits() {
		var data = state.culprits || { total_ms: 0, hits: 0, rows: [] };
		var rows = data.rows || [];
		var active = state.filters.component || '';
		var wrap = el( 'div', { class: 'ppm-culprits-wrap' }, [
			el( 'div', { class: 'ppm-chart-head' }, [
				el( 'h2', { text: __( 'culpritsTitle' ) } ),
				el( 'span', { class: 'ppm-muted', text: __( 'culpritsHint' ) } )
			] )
		] );

		if ( active ) {
			wrap.appendChild( el( 'div', { class: 'ppm-culprits-filter' }, [
				el( 'span', { text: sprintf( __( 'culpritsFilter' ), active ) } ),
				el( 'button', {
					type: 'button',
					class: 'button button-small',
					text: __( 'culpritsClear' ),
					onclick: function () {
						setComponentFilter( '' );
					}
				} )
			] ) );
		}

		if ( ! rows.length ) {
			wrap.appendChild( el( 'p', { class: 'ppm-muted', text: __( 'culpritsEmpty' ) } ) );
			return wrap;
		}

		wrap.appendChild( coverageBar( data.known_ms, data.unexplained_ms, data.legacy_ms, data.total_ms ) );
		if ( Number( data.legacy_ms ) > 0 ) {
			wrap.appendChild( el( 'p', { class: 'ppm-muted', text: __( 'culpritsLegacy' ) } ) );
		}
		wrap.appendChild( renderAttrRows( rows, { clickable: true, active: active, totalMs: data.total_ms } ) );
		wrap.appendChild( el( 'p', {
			class: 'ppm-muted ppm-culprits-foot',
			text: __( 'culpritsTotal' ) + ': ' + ms( data.total_ms ) + ' · ' + ( data.hits || 0 ) + ' ' + __( 'chartHitsAxis' )
		} ) );

		return wrap;
	}

	function renderSummary() {
		var summary = state.summary;
		if ( ! summary ) {
			return null;
		}

		return el( 'div', { class: 'ppm-cards' }, [
			card( __( 'recordsWindow' ), String( summary.records ) ),
			card( __( 'uniqueUrls' ), String( summary.urls ) ),
			card( __( 'worstTime' ), ms( summary.worst_ms ), severity( summary.worst_ms ) ),
			card( __( 'p95' ), ms( summary.p95_ms ), severity( summary.p95_ms ) ),
			card( __( 'avgTime' ), ms( summary.avg_ms ), severity( summary.avg_ms ) ),
			card( __( 'avgDbQueries' ), String( summary.avg_queries ) ),
			card( __( 'avgDbTime' ), ms( summary.avg_db_ms ) )
		] );
	}

	function renderStatusLine() {
		var settings = state.settings || {};
		var loader = state.loader || {};
		var parts = [];

		parts.push( __( 'thresholdLabel' ) + ' ' + ms( settings.threshold_ms ) );
		parts.push( __( 'retentionLabel' ) + ' ' + sprintf( __( 'retentionDays' ), settings.retention_days ) );
		parts.push( __( 'sqlProfile' ) + ' ' + ( settings.sql_profiling || 'off' ) );
		parts.push( __( 'hooksProfile' ) + ' ' + ( settings.hooks_profiling || 'off' ) );
		if ( Number( settings.sample_rate ) > 0 ) {
			parts.push( __( 'sampling' ) + ' ' + settings.sample_rate + '%' );
		}

		var children = [ el( 'span', { text: parts.join( ' · ' ) } ) ];

		if ( ! loader.installed ) {
			children.push( el( 'span', { class: 'ppm-pill ppm-warn', text: __( 'loaderMissing' ) } ) );
			children.push( el( 'button', {
				class: 'button button-small',
				text: __( 'installLoader' ),
				onclick: function () {
					toggleLoader( true );
				}
			} ) );
		} else {
			children.push( el( 'span', {
				class: 'ppm-pill ppm-ok',
				text: loader.up_to_date ? __( 'loaderActive' ) : __( 'loaderStale' )
			} ) );
			if ( ! loader.up_to_date ) {
				children.push( el( 'button', {
					class: 'button button-small',
					text: __( 'updateLoader' ),
					onclick: function () {
						toggleLoader( true );
					}
				} ) );
			}
			children.push( el( 'button', {
				class: 'button button-small',
				text: __( 'removeLoader' ),
				onclick: function () {
					toggleLoader( false );
				}
			} ) );
		}

		return el( 'div', { class: 'ppm-status' }, children );
	}

	function renderSettingsPanel() {
		if ( 'settings' !== state.activeTab ) {
			return null;
		}

		var settings = state.settings || {};
		var inputs = {};

		function numberField( key, label, hint ) {
			var input = el( 'input', { type: 'number', value: settings[ key ], min: 0 } );
			inputs[ key ] = function () {
				return Number( input.value );
			};
			return el( 'label', { class: 'ppm-field' }, [
				el( 'span', { text: label } ),
				input,
				hint ? el( 'em', { text: hint } ) : null
			] );
		}

		function checkField( key, label ) {
			var input = el( 'input', { type: 'checkbox', checked: !! Number( settings[ key ] ) } );
			inputs[ key ] = function () {
				return input.checked ? 1 : 0;
			};
			return el( 'label', { class: 'ppm-field ppm-field-check' }, [ input, el( 'span', { text: label } ) ] );
		}

		function choiceField( key, label, options, hint ) {
			var select = el( 'select', {} );
			options.forEach( function ( option ) {
				select.appendChild( el( 'option', {
					value: option.value,
					text: option.label,
					selected: option.value === settings[ key ]
				} ) );
			} );
			inputs[ key ] = function () {
				return select.value;
			};
			return el( 'label', { class: 'ppm-field' }, [
				el( 'span', { text: label } ),
				select,
				hint ? el( 'em', { text: hint } ) : null
			] );
		}

		function textField( key, label, hint ) {
			var input = el( 'input', { type: 'text', value: settings[ key ] || '' } );
			inputs[ key ] = function () {
				return input.value;
			};
			return el( 'label', { class: 'ppm-field ppm-field-wide' }, [
				el( 'span', { text: label } ),
				input,
				hint ? el( 'em', { text: hint } ) : null
			] );
		}

		var excludeInput = el( 'textarea', { rows: 3 } );
		excludeInput.value = settings.exclude_paths || '';
		inputs.exclude_paths = function () {
			return excludeInput.value;
		};

		return el( 'div', { class: 'ppm-panel' }, [
			el( 'h2', { text: __( 'settingsTitle' ) } ),
			el( 'div', { class: 'ppm-fields' }, [
				checkField( 'enabled', __( 'collectEnabled' ) ),
				numberField( 'threshold_ms', __( 'thresholdMs' ), __( 'thresholdHint' ) ),
				numberField( 'sample_rate', __( 'sampleRate' ), __( 'sampleHint' ) ),
				numberField( 'retention_days', __( 'retainDays' ), __( 'retainHint' ) ),
				numberField( 'max_records_per_min', __( 'maxPerMin' ), __( 'maxPerMinHint' ) ),
				choiceField( 'sql_profiling', __( 'sqlProfiling' ), [
					{ value: 'off', label: __( 'sqlOff' ) },
					{ value: 'timing', label: __( 'sqlTiming' ) },
					{ value: 'trace', label: __( 'sqlTrace' ) }
				], __( 'sqlProfilingHint' ) ),
				numberField( 'sql_slow_ms', __( 'slowQueryFrom' ) ),
				numberField( 'sql_max_rows', __( 'sqlMaxRows' ) ),
				numberField( 'sql_trace_depth', __( 'stackDepth' ) ),
				choiceField( 'hooks_profiling', __( 'hooksProfiling' ), [
					{ value: 'off', label: __( 'hooksOff' ) },
					{ value: 'deep', label: __( 'hooksDeep' ) },
					{ value: 'always', label: __( 'hooksAlways' ) }
				] ),
				numberField( 'hooks_max_rows', __( 'hooksMaxRows' ) ),
				numberField( 'hooks_stack_top', __( 'hooksStackTop' ), __( 'hooksStackTopHint' ) ),
				numberField( 'hooks_stack_min_ms', __( 'hooksStackMinMs' ), __( 'hooksStackMinHint' ) ),
				numberField( 'hooks_stack_sigs', __( 'hooksStackSigs' ), __( 'hooksStackSigsHint' ) ),
				( function () {
					var input = el( 'input', {
						type: 'text',
						value: settings.hooks_stack_watch || '',
						placeholder: 'get_category, query'
					} );
					inputs.hooks_stack_watch = function () {
						return input.value;
					};
					return el( 'label', { class: 'ppm-field ppm-field-wide' }, [
						el( 'span', { text: __( 'hooksWatch' ) } ),
						input,
						el( 'em', { text: __( 'hooksWatchHint' ) } )
					] );
				}() ),
				checkField( 'http_profiling', __( 'httpProfiling' ) ),
				checkField( 'track_frontend', __( 'trackFrontend' ) ),
				checkField( 'track_admin', __( 'trackAdmin' ) ),
				checkField( 'track_ajax', __( 'trackAjax' ) ),
				checkField( 'track_rest', __( 'trackRest' ) ),
				checkField( 'track_cron', __( 'trackCron' ) ),
				el( 'label', { class: 'ppm-field ppm-field-wide' }, [
					el( 'span', { text: __( 'excludePaths' ) } ),
					excludeInput
				] )
			] ),
			el( 'h2', { text: __( 'alertsTitle' ) } ),
			el( 'p', { class: 'ppm-muted', text: __( 'alertsHint' ) } ),
			el( 'div', { class: 'ppm-fields' }, [
				checkField( 'alert_enabled', __( 'alertEnabled' ) ),
				numberField( 'alert_window_hours', __( 'alertWindowHours' ) ),
				numberField( 'alert_p95_ms', __( 'alertP95Ms' ) ),
				numberField( 'alert_worst_ms', __( 'alertWorstMs' ) ),
				numberField( 'alert_cooldown_minutes', __( 'alertCooldown' ) ),
				choiceField( 'alert_audience', __( 'alertAudience' ), [
					{ value: 'human', label: __( 'humans' ) },
					{ value: 'bot', label: __( 'bots' ) },
					{ value: '', label: __( 'all' ) }
				] ),
				textField( 'alert_email', __( 'alertEmail' ), __( 'alertEmailHint' ) ),
				textField( 'alert_slack_webhook', __( 'alertSlack' ), __( 'alertSlackHint' ) ),
				textField( 'alert_telegram_bot_token', __( 'alertTelegramToken' ) ),
				textField( 'alert_telegram_chat_id', __( 'alertTelegramChat' ) )
			] ),
			el( 'p', { class: 'ppm-actions' }, [
				el( 'button', {
					class: 'button button-primary',
					text: __( 'save' ),
					onclick: function () {
						var patch = {};
						Object.keys( inputs ).forEach( function ( key ) {
							patch[ key ] = inputs[ key ]();
						} );
						saveSettings( patch );
					}
				} ),
				el( 'button', {
					class: 'button',
					text: __( 'alertTest' ),
					disabled: state.busy,
					onclick: function () {
						testAlerts();
					}
				} ),
				el( 'button', {
					class: 'button',
					text: __( 'deleteOld' ),
					onclick: function () {
						purge( 'old' );
					}
				} ),
				el( 'button', {
					class: 'button button-link-delete',
					text: __( 'deleteAll' ),
					onclick: function () {
						purge( 'all' );
					}
				} )
			] )
		] );
	}

	function renderComparePanel() {
		if ( 'compare' !== state.activeTab ) {
			return null;
		}

		var children = [
			el( 'div', { class: 'ppm-compare-toolbar' }, [
				el( 'h2', { text: __( 'compareTitle' ) } ),
				selectControl( __( 'comparePeriod' ), state.compareDays, [
					{ value: 7, label: __( 'compareWeek' ) },
					{ value: 3, label: __( 'compare3days' ) },
					{ value: 1, label: __( 'compareDay' ) }
				], function ( value ) {
					state.compareDays = Number( value );
					loadCompare();
				} ),
				selectControl( __( 'compareDimension' ), state.compareDimension, [
					{ value: 'url', label: __( 'groupByUrl' ) },
					{ value: 'path', label: __( 'groupByPath' ) },
					{ value: 'object_type', label: __( 'objectType' ) }
				], function ( value ) {
					state.compareDimension = value;
					loadCompare();
				} ),
				el( 'button', {
					class: 'button',
					text: state.compareLoading ? __( 'refreshing' ) : __( 'refresh' ),
					disabled: state.compareLoading,
					onclick: function () {
						loadCompare();
					}
				} )
			] )
		];

		if ( state.compareLoading && ! state.compare ) {
			children.push( el( 'p', { class: 'ppm-loading', text: __( 'loading' ) } ) );
			return el( 'div', { class: 'ppm-panel' }, children );
		}

		var compare = state.compare;
		if ( ! compare ) {
			return el( 'div', { class: 'ppm-panel' }, children );
		}

		if ( compare.needs_retention ) {
			children.push( el( 'p', { class: 'ppm-warn-text', text: sprintf( __( 'compareRetentionWarn' ), compare.retention_days, compare.days * 2 ) } ) );
		}

		children.push( el( 'p', { class: 'ppm-muted', text: sprintf(
			__( 'compareWindows' ),
			localTime( compare.current_from ),
			localTime( compare.current_to ),
			localTime( compare.previous_from ),
			localTime( compare.previous_to )
		) } ) );

		var cur = compare.current_summary || {};
		var prev = compare.previous_summary || {};
		children.push( el( 'div', { class: 'ppm-cards ppm-cards-compact' }, [
			card( __( 'compareCurrentP95' ), ms( cur.p95_ms ), severity( cur.p95_ms ) ),
			card( __( 'comparePreviousP95' ), ms( prev.p95_ms ), severity( prev.p95_ms ) ),
			card( __( 'compareCurrentWorst' ), ms( cur.worst_ms ), severity( cur.worst_ms ) ),
			card( __( 'comparePreviousWorst' ), ms( prev.worst_ms ), severity( prev.worst_ms ) )
		] ) );

		var head = el( 'thead', {}, [
			el( 'tr', {}, [
				el( 'th', { text: __( 'colPage' ) } ),
				el( 'th', { text: __( 'compareColCurrentAvg' ) } ),
				el( 'th', { text: __( 'compareColPreviousAvg' ) } ),
				el( 'th', { text: __( 'compareColDelta' ) } ),
				el( 'th', { text: __( 'colHits' ) } ),
				el( 'th', { text: __( 'colCulprit' ) } )
			] )
		] );

		var body = el( 'tbody', {}, ( compare.rows || [] ).map( function ( row ) {
			var deltaText = __( 'emDash' );
			var deltaClass = '';
			if ( row.is_new ) {
				deltaText = __( 'compareNew' );
				deltaClass = 'ppm-warn';
			} else if ( null !== row.delta_avg_ms && undefined !== row.delta_avg_ms ) {
				var sign = row.delta_avg_ms > 0 ? '+' : '';
				deltaText = sign + ms( row.delta_avg_ms );
				if ( null !== row.delta_avg_pct && undefined !== row.delta_avg_pct ) {
					deltaText += ' (' + sign + row.delta_avg_pct + '%)';
				}
				deltaClass = row.is_regression ? 'ppm-bad' : ( row.delta_avg_ms < 0 ? 'ppm-ok' : '' );
			}

			return el( 'tr', { class: row.is_regression ? 'ppm-row-regression' : '' }, [
				el( 'td', {}, [
					el( 'div', { class: 'ppm-url', text: row.label || row.url || row.group_key } ),
					row.is_regression ? el( 'span', { class: 'ppm-pill ppm-warn', text: __( 'compareRegression' ) } ) : null
				] ),
				el( 'td', { class: severity( row.current_avg_ms ), text: ms( row.current_avg_ms ) } ),
				el( 'td', { text: row.previous_hits ? ms( row.previous_avg_ms ) : __( 'emDash' ) } ),
				el( 'td', { class: deltaClass, text: deltaText } ),
				el( 'td', { text: String( row.current_hits ) + ( row.previous_hits ? ' / ' + row.previous_hits : '' ) } ),
				el( 'td', { class: 'ppm-hint', text: row.top_hint || __( 'emDash' ) } )
			] );
		} ) );

		if ( ! ( compare.rows || [] ).length ) {
			body.appendChild( el( 'tr', {}, [
				el( 'td', { colspan: '6', text: __( 'compareEmpty' ) } )
			] ) );
		}

		children.push( el( 'table', { class: 'ppm-table widefat striped' }, [ head, body ] ) );

		return el( 'div', { class: 'ppm-panel' }, children );
	}

	function renderTable() {
		var head = el( 'thead', {}, [
			el( 'tr', {}, [
				el( 'th', { text: '' } ),
				el( 'th', { text: __( 'colPage' ) } ),
				el( 'th', { text: __( 'colWorst' ) } ),
				el( 'th', { text: __( 'colAvg' ) } ),
				el( 'th', { text: __( 'colHits' ) } ),
				el( 'th', { text: __( 'colDb' ) } ),
				el( 'th', { text: __( 'colQueries' ) } ),
				el( 'th', { text: __( 'colHttp' ) } ),
				el( 'th', { text: __( 'colMemory' ) } ),
				el( 'th', { text: __( 'colCulprit' ) } ),
				el( 'th', { text: __( 'colLast' ) } )
			] )
		] );

		var body = el( 'tbody', {} );

		if ( ! state.rows.length ) {
			body.appendChild( el( 'tr', {}, [
				el( 'td', { colspan: 11, class: 'ppm-empty' }, [
					el( 'p', { text: __( 'emptyTitle' ) } ),
					el( 'p', { text: __( 'emptyHint' ) } )
				] )
			] ) );
		}

		state.rows.forEach( function ( row ) {
			var expanded = state.expandedKey === row.group_key;
			var label = 'path' === state.filters.group ? row.path : row.url;

			body.appendChild( el( 'tr', {
				class: 'ppm-row' + ( expanded ? ' ppm-row-open' : '' ),
				onclick: function () {
					toggleRow( row );
				}
			}, [
				el( 'td', { class: 'ppm-toggle', text: expanded ? '▾' : '▸' } ),
				el( 'td', { class: 'ppm-url' }, [
					el( 'span', { class: 'ppm-url-text', text: label || '/' } ),
					row.has_bot && ! row.all_bots ? el( 'span', { class: 'ppm-pill ppm-warn', text: __( 'hasBots' ) } ) : null,
					row.all_bots ? el( 'span', { class: 'ppm-pill ppm-warn', text: __( 'bots' ) } ) : null,
					el( 'a', {
						class: 'ppm-open-link',
						href: absoluteUrl( label ),
						target: '_blank',
						rel: 'noopener',
						text: __( 'open' ),
						onclick: function ( event ) {
							event.stopPropagation();
						}
					} )
				] ),
				el( 'td', { class: severity( row.worst_ms ), text: ms( row.worst_ms ) } ),
				el( 'td', { text: ms( row.avg_ms ) } ),
				el( 'td', { text: String( row.hits ) } ),
				el( 'td', { text: ms( row.db_ms ) } ),
				el( 'td', { text: String( row.db_queries ) } ),
				el( 'td', { text: row.http_ms ? ms( row.http_ms ) : __( 'emDash' ) } ),
				el( 'td', { text: kb( row.memory_peak_kb ) } ),
				el( 'td', { class: 'ppm-hint', text: row.top_hint || __( 'emDash' ) } ),
				el( 'td', { text: localTime( row.last_seen ) } )
			] ) );

			if ( expanded ) {
				body.appendChild( el( 'tr', { class: 'ppm-detail-row' }, [
					el( 'td', { colspan: 11 }, [ renderExpanded() ] )
				] ) );
			}
		} );

		return el( 'table', { class: 'widefat striped ppm-table' }, [ head, body ] );
	}

	function renderExpanded() {
		if ( state.requestsLoading ) {
			return el( 'p', { class: 'ppm-loading', text: __( 'loadingRequests' ) } );
		}

		if ( ! state.requests.length ) {
			return el( 'p', { text: __( 'noRequests' ) } );
		}

		var list = el( 'div', { class: 'ppm-requests' }, state.requests.map( function ( request ) {
			var active = state.detail && state.detail.request && state.detail.request.id === request.id;

			return el( 'button', {
				class: 'ppm-request' + ( active ? ' ppm-request-active' : '' ),
				onclick: function () {
					loadDetail( request.id );
				}
			}, [
				el( 'strong', { class: severity( request.total_ms ), text: ms( request.total_ms ) } ),
				el( 'span', { text: localTime( request.created_at ) } ),
				el( 'span', { text: sprintf( __( 'dbQueriesLine' ), ms( request.db_ms ), request.db_queries ) } ),
				request.http_calls ? el( 'span', { text: __( 'colHttp' ) + ' ' + ms( request.http_ms ) } ) : null,
				request.is_bot ? el( 'span', { class: 'ppm-pill ppm-warn', text: __( 'bot' ) } ) : el( 'span', { class: 'ppm-pill ppm-ok', text: __( 'human' ) } ),
				request.is_deep ? el( 'span', { class: 'ppm-pill', text: 'deep' } ) : null,
				request.is_logged_in ? el( 'span', { class: 'ppm-pill', text: __( 'loggedIn' ) } ) : null,
				el( 'span', { class: 'ppm-request-hint', text: request.top_hint || '' } )
			] );
		} ) );

		var children = [ list ];

		if ( state.detailLoading ) {
			children.push( el( 'p', { class: 'ppm-loading', text: __( 'loadingDetail' ) } ) );
		} else if ( state.detail ) {
			children.push( renderDetail( state.detail ) );
		} else {
			children.push( el( 'p', { class: 'ppm-muted', text: __( 'pickRequest' ) } ) );
		}

		return el( 'div', {}, children );
	}

	function framesNode( frames, isDeepRequest ) {
		if ( ! frames || ! frames.length ) {
			var hint = isDeepRequest
				? __( 'stackEmptyDeep' )
				: __( 'stackEmptyNormal' );
			return el( 'p', { class: 'ppm-muted', text: hint } );
		}

		return el( 'ol', { class: 'ppm-frames' }, frames.map( function ( frame ) {
			var location = frame.file || '';
			if ( frame.line ) {
				location += ':' + frame.line;
			}

			return el( 'li', {}, [
				frame.component ? el( 'span', { class: 'ppm-pill ppm-pill-component', text: frame.component } ) : null,
				el( 'code', { text: location } ),
				frame.function ? el( 'span', { class: 'ppm-muted', text: ' ' + frame.function } ) : null
			] );
		} ) );
	}

	function phasesFromMarks( marks, totalMs ) {
		var events = [];

		( marks || [] ).forEach( function ( mark ) {
			if ( null !== mark.start && undefined !== mark.start ) {
				events.push( { at: mark.start, label: mark.name + ' ' + __( 'phaseStart' ) } );
			}
			if ( null !== mark.end && undefined !== mark.end ) {
				events.push( { at: mark.end, label: mark.name + ' ' + __( 'phaseEnd' ) } );
			}
		} );

		events.sort( function ( a, b ) {
			return a.at - b.at;
		} );

		var phases = [];
		var previous = { at: 0, label: __( 'phasePhpStart' ) };

		events.forEach( function ( event ) {
			var duration = event.at - previous.at;
			if ( duration >= 1 ) {
				phases.push( {
					label: previous.label + ' → ' + event.label,
					from: previous.at,
					ms: duration
				} );
			}
			previous = event;
		} );

		if ( totalMs - previous.at >= 1 ) {
			phases.push( {
				label: previous.label + ' → ' + __( 'phaseEndRequest' ),
				from: previous.at,
				ms: totalMs - previous.at
			} );
		}

		return phases;
	}

	function renderPhases( detail ) {
		var total = detail.request.total_ms || 1;
		var phases = phasesFromMarks( detail.marks, total );

		if ( ! phases.length ) {
			return el( 'p', { class: 'ppm-muted', text: __( 'phasesNone' ) } );
		}

		return el( 'div', { class: 'ppm-phases' }, phases.map( function ( phase ) {
			var width = Math.max( 0.5, ( phase.ms / total ) * 100 );
			var offset = Math.min( 99, ( phase.from / total ) * 100 );

			return el( 'div', { class: 'ppm-phase' }, [
				el( 'span', { class: 'ppm-phase-label', text: phase.label } ),
				el( 'span', { class: 'ppm-phase-track' }, [
					el( 'span', {
						class: 'ppm-phase-bar ' + severity( phase.ms ),
						style: 'margin-left:' + offset.toFixed( 2 ) + '%;width:' + width.toFixed( 2 ) + '%'
					} )
				] ),
				el( 'span', { class: 'ppm-phase-value', text: ms( phase.ms ) } )
			] );
		} ) );
	}

	function section( title, subtitle, content ) {
		return el( 'section', { class: 'ppm-section' }, [
			el( 'h3', { text: title } ),
			subtitle ? el( 'p', { class: 'ppm-muted', text: subtitle } ) : null,
			content
		] );
	}

	function renderDetail( detail ) {
		var request = detail.request;
		var meta = detail.meta || {};
		var phpMs = Math.max( 0, request.total_ms - request.db_ms - request.http_ms );

		var facts = el( 'div', { class: 'ppm-cards ppm-cards-compact' }, [
			card( __( 'total' ), ms( request.total_ms ), severity( request.total_ms ) ),
			card( __( 'genToShutdown' ), ms( request.wp_ms ) ),
			card( __( 'phpNoSqlHttp' ), ms( phpMs ) ),
			card( __( 'sql' ), sprintf( __( 'dbQueriesLine' ), ms( request.db_ms ), request.db_queries ) ),
			card( __( 'externalHttp' ), request.http_calls ? ms( request.http_ms ) + ' / ' + request.http_calls : __( 'emDash' ) ),
			card( __( 'memory' ), kb( request.memory_peak_kb ) ),
			card( __( 'template' ), request.template || __( 'emDash' ) ),
			card( __( 'object' ), request.object_type ? request.object_type + ( request.object_id ? ' #' + request.object_id : '' ) : __( 'emDash' ) )
		] );

		var flags = el( 'p', { class: 'ppm-flags' }, [
			el( 'span', { class: 'ppm-pill', text: __( 'reasonPrefix' ) + ' ' + request.reason } ),
			el( 'span', { class: 'ppm-pill', text: request.object_cache ? __( 'withObjectCache' ) : __( 'noObjectCache' ) } ),
			el( 'span', { class: 'ppm-pill', text: request.is_deep ? __( 'deepProfile' ) : __( 'normalMode' ) } ),
			meta.savequeries ? el( 'span', { class: 'ppm-pill ppm-ok', text: __( 'sqlExact' ) } ) : el( 'span', { class: 'ppm-pill', text: __( 'sqlApprox' ) } ),
			meta.hooks_on ? el( 'span', { class: 'ppm-pill', text: __( 'hooksInflated' ) } ) : null,
			meta.is_bot || request.is_bot ? el( 'span', { class: 'ppm-pill ppm-warn', text: __( 'bot' ) } ) : el( 'span', { class: 'ppm-pill ppm-ok', text: __( 'human' ) } ),
			el( 'span', { class: 'ppm-pill', text: __( 'colHttp' ) + ' ' + request.status_code } )
		] );

		var sections = [ facts, flags ];

		var attr = detail.attribution || {};
		var attrRows = attr.rows || [];
		if ( attrRows.length ) {
			sections.push( section(
				__( 'attrTitle' ),
				__( 'attrSub' ),
				el( 'div', {}, [
					coverageBar( attr.known_ms, attr.unexplained_ms, 0, request.total_ms ),
					renderAttrRows( attrRows, { clickable: false, totalMs: request.total_ms } )
				] )
			) );
		} else {
			sections.push( section( __( 'attrTitle' ), '', el( 'p', { class: 'ppm-muted', text: __( 'attrEmpty' ) } ) ) );
		}

		sections.push( section( __( 'sectionPhases' ), __( 'sectionPhasesSub' ), renderPhases( detail ) ) );

		if ( ( detail.queries || [] ).length ) {
			sections.push( section(
				__( 'sectionSlowSql' ),
				__( 'sectionSlowSqlSub' ),
				el( 'div', { class: 'ppm-list' }, detail.queries.map( function ( query ) {
					return el( 'div', { class: 'ppm-item' }, [
						el( 'div', { class: 'ppm-item-head' }, [
							el( 'strong', { class: severity( query.ms ), text: ms( query.ms ) } )
						] ),
						el( 'pre', { class: 'ppm-sql', text: query.sql } ),
						framesNode( query.frames, !! request.is_deep )
					] );
				} ) )
			) );
		}

		if ( ( detail.query_groups || [] ).length ) {
			sections.push( section(
				__( 'sectionGroups' ),
				__( 'sectionGroupsSub' ),
				el( 'div', { class: 'ppm-list' }, detail.query_groups.map( function ( group ) {
					return el( 'div', { class: 'ppm-item' }, [
						el( 'div', { class: 'ppm-item-head' }, [
							el( 'strong', { class: severity( group.ms ), text: ms( group.ms ) } ),
							el( 'span', { text: '× ' + group.count } ),
							el( 'span', { class: 'ppm-muted', text: __( 'maxMs' ) + ' ' + ms( group.max_ms ) } )
						] ),
						el( 'pre', { class: 'ppm-sql', text: group.sql } ),
						framesNode( group.frames, !! request.is_deep )
					] );
				} ) )
			) );
		}

		if ( ( detail.http || [] ).length ) {
			sections.push( section(
				__( 'sectionHttp' ),
				__( 'sectionHttpSub' ),
				el( 'div', { class: 'ppm-list' }, detail.http.map( function ( call ) {
					return el( 'div', { class: 'ppm-item' }, [
						el( 'div', { class: 'ppm-item-head' }, [
							el( 'strong', { class: severity( call.ms ), text: call.open ? __( 'unfinished' ) : ms( call.ms ) } ),
							el( 'span', { text: call.method } ),
							el( 'span', { class: 'ppm-muted', text: call.code ? __( 'codePrefix' ) + ' ' + call.code : '' } ),
							call.error ? el( 'span', { class: 'ppm-warn', text: call.error } ) : null
						] ),
						el( 'code', { class: 'ppm-http-url', text: call.url } ),
						framesNode( call.frames, !! request.is_deep )
					] );
				} ) )
			) );
		}

		if ( ( detail.hooks || [] ).length ) {
			sections.push( section(
				__( 'sectionHooks' ),
				__( 'sectionHooksSub' ),
				el( 'table', { class: 'widefat striped ppm-subtable' }, [
					el( 'thead', {}, [
						el( 'tr', {}, [
							el( 'th', { text: __( 'colHook' ) } ),
							el( 'th', { text: __( 'colTime' ) } ),
							el( 'th', { text: __( 'colFires' ) } ),
							el( 'th', { text: __( 'colPlugins' ) } )
						] )
					] ),
					el( 'tbody', {}, detail.hooks.map( function ( hook ) {
						var hookCell = [ el( 'code', { text: hook.hook } ) ];
						if ( hook.sample ) {
							hookCell.push( el( 'div', {
								class: 'ppm-muted',
								style: 'margin-top:6px;font-size:12px;line-height:1.35;word-break:break-word;white-space:pre-wrap',
								text: __( 'stackLabel' ) + '\n' + hook.sample
							} ) );
						}
						return el( 'tr', {}, [
							el( 'td', {}, hookCell ),
							el( 'td', { class: severity( hook.ms ), text: ms( hook.ms ) } ),
							el( 'td', { text: String( hook.fires ) } ),
							el( 'td', { text: hook.components || __( 'emDash' ) } )
						] );
					} ) )
				] )
			) );
		} else {
			sections.push( section(
				__( 'sectionHooks' ),
				null,
				el( 'p', { class: 'ppm-muted', text: __( 'hooksNotMeasured' ) } )
			) );
		}

		sections.push( section( __( 'environment' ), null, el( 'p', { class: 'ppm-muted', text: [
			'PHP ' + ( meta.php || '?' ),
			'WP ' + ( meta.wp || '?' ),
			__( 'memoryLimit' ) + ' ' + ( meta.memory_limit || '?' ),
			__( 'activePlugins' ) + ' ' + ( meta.plugins || '?' ),
			__( 'hookFires' ) + ' ' + ( meta.hook_fires || 0 ),
			meta.ua ? 'UA: ' + meta.ua : ''
		].filter( Boolean ).join( ' · ' ) } ) ) );

		return el( 'div', { class: 'ppm-detail' }, sections );
	}

	function render() {
		root.textContent = '';

		var children = [ renderTabs() ];

		if ( state.error ) {
			children.push( el( 'div', { class: 'notice notice-error' }, [ el( 'p', { text: state.error } ) ] ) );
		}
		if ( state.notice ) {
			children.push( el( 'div', { class: 'notice notice-info' }, [ el( 'p', { text: state.notice } ) ] ) );
		} else if ( state.deep && 'monitor' === state.activeTab ) {
			children.push( el( 'div', { class: 'notice notice-info' }, [ el( 'p', { text: __( 'deepBanner' ) } ) ] ) );
		}

		if ( 'monitor' === state.activeTab ) {
			children.push( renderToolbar() );
			children.push( renderStatusLine() );
			children.push( renderSummary() );
			children.push( renderTrendChart() );
			children.push( renderCulprits() );
			children.push( renderTable() );
		} else if ( 'compare' === state.activeTab ) {
			children.push( renderComparePanel() );
		} else if ( 'settings' === state.activeTab ) {
			children.push( renderSettingsPanel() );
		}

		children.filter( Boolean ).forEach( function ( child ) {
			root.appendChild( child );
		} );
	}

	loadOverview();
}() );
