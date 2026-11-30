<?php
/**
 * LP2M Reward Report — laporan pengajuan Reward Jurnal untuk dashboard SPA.
 *
 * Endpoint (butuh admin login via Basic Auth):
 *   GET /lp2m/v1/reward-jurnal/report  → JSON { success, total, ringkasan, data[] }
 *
 * Data pengajuan bersifat MULTI-DIMENSI: satu pengajuan bisa memuat beberapa
 * artikel, buku, HAKI, dan seminar sekaligus (masing-masing array baris). Karena
 * itu:
 *   - filter `jenis` menguji apakah pengajuan PUNYA baris pada seksi tersebut
 *     (bukan label turunan `jenis_reward` yang hanya menandai seksi pertama),
 *   - tiap baris hasil membawa `karya[]` berisi rincian per seksi + `items[]`
 *     berisi rincian per baris (dipakai export Excel di sisi klien),
 *   - export dilakukan di browser (SheetJS) agar data multi-baris tetap utuh;
 *     endpoint PDF sudah dihapus.
 *
 * Filter (query params, opsional):
 *   jenis   = artikel | buku | haki | seminar
 *   status  = nilai meta _status (default: semua)
 *   dari    = Y-m-d (batas awal tanggal pengajuan)
 *   sampai  = Y-m-d (batas akhir tanggal pengajuan)
 *   search  = cari di nama dosen / judul semua karya / nomor registrasi
 *
 * @package itsi
 */

defined( 'ABSPATH' ) || exit;

/* ════════════════════════════════════════════════════════════
 *  ROUTES
 * ════════════════════════════════════════════════════════════ */

add_action( 'rest_api_init', 'itsi_reward_report_register_routes' );

function itsi_reward_report_register_routes() {

	register_rest_route(
		'lp2m/v1',
		'/reward-jurnal/report',
		array(
			'methods'             => 'GET',
			'callback'            => 'itsi_reward_report_handle',
			'permission_callback' => 'itsi_reward_report_check_permission',
		)
	);
}

/**
 * Hanya admin (kelola opsi) boleh melihat laporan semua pengaju.
 */
function itsi_reward_report_check_permission() {
	if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
		return new \WP_Error(
			'rest_forbidden',
			'Anda tidak punya akses ke laporan reward jurnal.',
			array( 'status' => 403 )
		);
	}
	return true;
}

/* ════════════════════════════════════════════════════════════
 *  HELPERS — ambil & bentuk data
 * ════════════════════════════════════════════════════════════ */

/**
 * Label tampilan jenis karya.
 */
function itsi_reward_report_jenis_label( string $jenis ): string {
	$map = array(
		'artikel' => 'Artikel/Jurnal',
		'buku'    => 'Buku',
		'haki'    => 'HAKI',
		'seminar' => 'Seminar',
	);
	return $map[ $jenis ] ?? ( '' !== $jenis ? ucfirst( $jenis ) : '-' );
}

/**
 * Ambil baris satu seksi sebagai array (aman bila helper seksi belum ada).
 */
function itsi_reward_report_items( int $post_id, string $jenis ): array {
	if ( ! function_exists( 'itsi_reward_get_items' ) || '' === $jenis ) {
		return array();
	}
	return itsi_reward_get_items( $jenis, $post_id );
}

/** Judul satu baris sesuai seksi (seminar: judul paper, fallback penyelenggara). */
function itsi_reward_report_item_title( string $jenis, array $item ): string {
	if ( 'seminar' === $jenis ) {
		$judul = trim( (string) ( $item['judul_paper'] ?? '' ) );
		return '' !== $judul ? $judul : trim( (string) ( $item['penyelenggara'] ?? '' ) );
	}
	return trim( (string) ( $item['judul'] ?? '' ) );
}

/** URL berkas satu baris (semua field file seksi tsb). */
function itsi_reward_report_item_files( string $jenis, array $item ): array {
	if ( ! function_exists( 'itsi_reward_file_keys' ) ) {
		return array();
	}
	$out = array();
	foreach ( itsi_reward_file_keys( $jenis ) as $key ) {
		foreach ( (array) ( $item[ $key ] ?? array() ) as $attachment_id ) {
			$url = wp_get_attachment_url( (int) $attachment_id );
			if ( $url ) {
				$out[] = $url;
			}
		}
	}
	return $out;
}

/**
 * Rincian semua seksi yang terisi pada satu pengajuan.
 *
 * @return array[] Tiap entri: jenis, jenis_label, jumlah, judul, kategori, url, items[]
 */
function itsi_reward_report_karya( int $post_id ): array {
	$kinds = function_exists( 'itsi_reward_section_kinds' )
		? itsi_reward_section_kinds()
		: array( 'artikel', 'buku', 'haki', 'seminar' );

	$out = array();
	foreach ( $kinds as $jenis ) {
		$items = itsi_reward_report_items( $post_id, $jenis );
		if ( empty( $items ) ) {
			continue;
		}

		$tax     = function_exists( 'itsi_reward_section' ) ? (string) ( itsi_reward_section( $jenis )['taxonomy'] ?? '' ) : '';
		$titles  = array();
		$flat    = array();
		$url     = '';
		$kategori = array();

		foreach ( $items as $i => $item ) {
			$title = itsi_reward_report_item_title( $jenis, $item );
			if ( '' !== $title ) {
				$titles[] = $title;
			}
			if ( '' === $url && '' !== (string) ( $item['url'] ?? '' ) ) {
				$url = (string) $item['url'];
			}
			$nama_kat = (string) ( $item[ $tax . '_name' ] ?? '' );
			if ( '' !== $nama_kat ) {
				$kategori[] = $nama_kat;
			}

			$flat[] = array(
				'no'             => $i + 1,
				'judul'          => $title,
				'url'            => (string) ( $item['url'] ?? '' ),
				'kategori'       => $nama_kat,
				'nomor_dokumen'  => (string) ( $item['nomor_dokumen'] ?? '' ),
				'penyelenggara'  => (string) ( $item['penyelenggara'] ?? '' ),
				'files'          => itsi_reward_report_item_files( $jenis, $item ),
			);
		}

		$out[] = array(
			'jenis'       => $jenis,
			'jenis_label' => itsi_reward_report_jenis_label( $jenis ),
			'jumlah'      => count( $items ),
			'judul'       => implode( '; ', $titles ),
			'kategori'    => implode( ', ', array_values( array_unique( $kategori ) ) ),
			'url'         => $url,
			'items'       => $flat,
		);
	}

	return $out;
}

/**
 * Bangun daftar baris laporan sesuai filter.
 *
 * @return array{ rows: array[], ringkasan: array, total: int }
 */
function itsi_reward_report_build( \WP_REST_Request $request ): array {
	$jenis  = sanitize_key( (string) $request->get_param( 'jenis' ) );
	$status = sanitize_key( (string) $request->get_param( 'status' ) );
	$dari   = sanitize_text_field( (string) $request->get_param( 'dari' ) );
	$sampai = sanitize_text_field( (string) $request->get_param( 'sampai' ) );
	$search = sanitize_text_field( (string) $request->get_param( 'search' ) );

	$args = array(
		'post_type'      => 'reward_jurnal',
		'post_status'    => 'publish',
		'posts_per_page' => 1000,
		'orderby'        => 'date',
		'order'          => 'DESC',
	);

	$date_query = array();
	$dari_ok    = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $dari );
	$sampai_ok  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $sampai );
	if ( $dari_ok ) {
		$date_query['after'] = $dari . ' 00:00:00';
	}
	if ( $sampai_ok ) {
		$date_query['before'] = $sampai . ' 23:59:59';
	}
	if ( ! empty( $date_query ) ) {
		$args['date_query'] = array( $date_query );
	}

	$posts = get_posts( $args );

	$rows      = array();
	$ringkasan = array( 'artikel' => 0, 'buku' => 0, 'haki' => 0, 'seminar' => 0 );
	$kinds     = array_keys( $ringkasan );

	foreach ( $posts as $post ) {
		$pid    = (int) $post->ID;
		$status_row = (string) get_post_meta( $pid, '_status', true );

		if ( '' !== $status && $status !== $status_row ) {
			continue;
		}

		$karya = itsi_reward_report_karya( $pid );
		if ( empty( $karya ) ) {
			continue;
		}

		// Filter jenis: pengajuan lolos bila PUNYA baris pada seksi itu.
		if ( '' !== $jenis ) {
			$karya = array_values(
				array_filter(
					$karya,
					static function ( $k ) use ( $jenis ) {
						return $k['jenis'] === $jenis;
					}
				)
			);
			if ( empty( $karya ) ) {
				continue;
			}
		}

		$nama  = (string) get_post_meta( $pid, 'nama_dosen', true );
		$reg   = (string) get_post_meta( $pid, '_reg_no', true );
		$judul = implode( '; ', array_filter( wp_list_pluck( $karya, 'judul' ) ) );

		// Filter pencarian: nama / semua judul karya / nomor registrasi.
		if ( '' !== $search ) {
			$haystack = mb_strtolower( $nama . ' ' . $judul . ' ' . $reg, 'UTF-8' );
			if ( false === mb_strpos( $haystack, mb_strtolower( $search, 'UTF-8' ) ) ) {
				continue;
			}
		}

		$jenis_list = wp_list_pluck( $karya, 'jenis' );
		$total_item = 0;
		foreach ( $karya as $k ) {
			$total_item += (int) $k['jumlah'];
		}

		// Ringkasan menghitung pengajuan yang MEMUAT seksi tsb (bisa > total baris).
		foreach ( $kinds as $kind ) {
			if ( in_array( $kind, $jenis_list, true ) ) {
				++$ringkasan[ $kind ];
			}
		}

		$rows[] = array(
			'id'          => $pid,
			'reg_no'      => $reg,
			'tanggal'     => function_exists( 'wp_date' )
				? wp_date( 'Y-m-d H:i', strtotime( (string) $post->post_date ) )
				: (string) $post->post_date,
			'nama_dosen'  => $nama,
			'whatsapp'    => (string) get_post_meta( $pid, 'no_whatsapp', true ),
			'status'      => '' !== $status_row ? $status_row : 'submitted',
			// Ringkasan multi-seksi.
			'jenis'       => implode( ',', $jenis_list ),
			'jenis_list'  => $jenis_list,
			'jenis_label' => implode( ', ', wp_list_pluck( $karya, 'jenis_label' ) ),
			'total_karya' => $total_item,
			'judul'       => $judul,
			'url'         => (string) ( $karya[0]['url'] ?? '' ),
			'kategori'    => implode( ', ', array_filter( wp_list_pluck( $karya, 'kategori' ) ) ),
			// Rincian per seksi + per baris (dipakai export Excel).
			'karya'       => $karya,
		);
	}

	return array(
		'rows'      => $rows,
		'ringkasan' => $ringkasan,
		'total'     => count( $rows ),
	);
}

/* ════════════════════════════════════════════════════════════
 *  JSON ENDPOINT
 * ════════════════════════════════════════════════════════════ */

function itsi_reward_report_handle( \WP_REST_Request $request ) {
	$built = itsi_reward_report_build( $request );

	return new \WP_REST_Response(
		array(
			'success'   => true,
			'total'     => $built['total'],
			'ringkasan' => $built['ringkasan'],
			'data'      => $built['rows'],
		),
		200
	);
}
