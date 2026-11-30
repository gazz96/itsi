<?php
/**
 * Reward Jurnal / Publikasi Dosen — LP2M CPT support.
 *
 * Mendaftarkan metabox TypeRocket untuk CPT `reward_jurnal` dan mengekspos
 * meta fields ke REST API sehingga SPA LP2M (formulir reward publikasi dosen)
 * bisa menulis/membaca pengajuan secara langsung.
 *
 * Field yang didukung (terbagi 5 tab di metabox):
 *   Data Diri       : jenis_reward, nama_dosen, no_whatsapp
 *   Artikel/Jurnal  : artikel_items[] (REPEATER — boleh lebih dari satu artikel).
 *                     Tiap baris: judul, url, kategori_jurnal_id,
 *                     file_artikel (≤5 PDF), file_proposal_artikel (≤5 PDF),
 *                     bukti_bayar (opsional).
 *   Buku            : judul_buku, url_buku, kategori_buku, cover_depan_buku,
 *                     halaman_isbn, bukti_bayar_buku
 *   HAKI            : judul_haki, nomor_dokumen_haki, kategori_haki, sertifikat_haki
 *   Seminar         : penyelenggara_seminar, judul_paper_seminar, kategori_seminar,
 *                     sertifikat_pemateri, dokumentasi_seminar
 *
 * KOMPATIBILITAS DATA LAMA: pengajuan lama hanya punya SATU artikel dan disimpan
 * sebagai meta datar (judul_artikel, url_artikel, file_artikel, file_artikel_ids,
 * file_proposal_artikel, file_proposal_artikel_ids, bukti_bayar, term
 * kategori_jurnal). Meta datar itu TIDAK diubah/dihapus. Bacaan selalu lewat
 * itsi_reward_get_artikel_items() yang otomatis membungkus data lama menjadi satu
 * baris; penulisan baru menyimpan array multi-baris di meta `artikel_items` dan
 * tetap menyinkronkan meta datar dari baris pertama agar pembaca lama (laporan,
 * PDF, REST) tetap jalan.
 *
 * File disimpan sebagai attachment ID: per baris array `{file_key}` (array int),
 * dan untuk baris pertama tetap ditulis `{file_key}` (int) + `{file_key}_ids`
 * (array int) seperti pola lama.
 *
 * @package itsi
 */

defined( 'ABSPATH' ) || exit;

/* ════════════════════════════════════════════════════════════
 *  METABOX — Detail Reward Jurnal
 * ════════════════════════════════════════════════════════════ */

add_action( 'typerocket_loaded', function () {

	tr_meta_box( 'Detail Reward Jurnal' )
		->addPostType( 'reward_jurnal' )
		->setCallback(
			function () {
				$form = \TypeRocket\Utility\Helper::form();
				$tabs = \TypeRocket\Elements\Tabs::new();
				$post_id = (int) get_the_ID();

				/* ─── TAB 1: Data Diri ─── */
				$tabs->tab( 'Data Diri', 'dashicons-id', array(
					'<div style="display:grid;grid-template-columns:1fr;gap:1rem">'
					. '<div>' . $form->select( 'jenis_reward' )->setLabel( 'Jenis Karya / Publikasi' )->setOptions( array(
						'Artikel / Jurnal' => 'artikel',
						'Buku'             => 'buku',
						'HAKI (Hak Kekayaan Intelektual)' => 'haki',
						'Seminar'          => 'seminar',
					) )->setAttribute( 'style', 'width:100%' ) . '</div>'
					. '</div>'
					. '<div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-top:1rem">'
					. '<div>' . $form->text( 'nama_dosen' )->setLabel( 'Nama Dosen' )->setAttribute( 'placeholder', 'Dr. Nama Lengkap, M.Pd.' ) . '</div>'
					. '<div>' . $form->text( 'no_whatsapp' )->setLabel( 'Nomor HP / WhatsApp' )->setAttribute( 'placeholder', '08xxxxxxxxxx' ) . '</div>'
					. '</div>'
				) );

				/* ─── TAB 2: Artikel / Jurnal (REPEATER) ─── */
				// Pengajuan lama menyimpan SATU artikel di meta datar. Seed repeater
				// dari data lama (sekali) agar admin melihat isinya dan tidak hilang
				// saat menyimpan. Meta datar lama TIDAK dihapus.
				if ( $post_id > 0 && ! metadata_exists( 'post', $post_id, 'artikel_items' ) ) {
					$legacy_items = itsi_reward_get_artikel_items( $post_id );
					if ( ! empty( $legacy_items ) ) {
						update_post_meta( $post_id, 'artikel_items', $legacy_items );
					}
				}

				// Opsi kategori jurnal = term taxonomy (dinamis).
				$kat_options = array( '— Pilih kategori —' => '' );
				$kat_terms   = get_terms( array( 'taxonomy' => 'kategori_jurnal', 'hide_empty' => false ) );
				if ( ! is_wp_error( $kat_terms ) ) {
					foreach ( $kat_terms as $term ) {
						$kat_options[ $term->name ] = (string) $term->term_id;
					}
				}

				$artikel_repeater = $form->repeater( 'artikel_items' )
					->setLabel( 'Daftar Artikel / Jurnal' )
					->setHelp( 'Boleh lebih dari satu artikel — klik "Add New" untuk menambah baris. File bisa diganti dari sini (1 file per baris); unggahan multi-file (sampai 5 PDF) dilakukan dosen lewat formulir publik dan tetap tersimpan bila tidak diganti.' )
					->setFields( array(
						$form->text( 'judul' )->setLabel( 'Judul Artikel' )->setAttribute( 'placeholder', 'Judul lengkap artikel' ),
						$form->text( 'url' )->setLabel( 'URL Artikel' )->setAttribute( 'placeholder', 'https://doi.org/...' ),
						$form->select( 'kategori_jurnal_id' )->setLabel( 'Kategori Jurnal' )->setOptions( $kat_options )->setAttribute( 'style', 'width:100%' ),
						$form->file( 'file_artikel' )->setLabel( 'File Artikel (1 file)' )->setHelp( 'PDF, maks 10 MB. Kosongkan bila tidak diganti.' ),
						$form->file( 'file_proposal_artikel' )->setLabel( 'File Proposal Penelitian (1 file)' )->setHelp( 'PDF, maks 10 MB. Kosongkan bila tidak diganti.' ),
						$form->file( 'bukti_bayar' )->setLabel( 'Bukti Bayar (opsional)' )->setHelp( 'PDF/gambar, maks 10 MB.' ),
					) );

				$tabs->tab( 'Artikel / Jurnal', 'dashicons-media-document', array(
					'<div style="margin-bottom:1rem">' . $artikel_repeater . '</div>'
					. itsi_reward_artikel_files_note( $post_id )
				) );

				/* ─── TAB 3: Buku ─── */
				$tabs->tab( 'Buku', 'dashicons-book', array(
					'<div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">'
					. '<div>' . $form->text( 'judul_buku' )->setLabel( 'Judul Buku' )->setAttribute( 'placeholder', 'Judul lengkap buku' ) . '</div>'
					. '<div>' . $form->text( 'url_buku' )->setLabel( 'URL Buku' )->setAttribute( 'placeholder', 'https://...' ) . '</div>'
					. '</div>'
					. '<div style="margin-top:1rem">' . $form->file( 'cover_depan_buku' )->setLabel( 'Cover Depan Buku' )
						->setHelp( '1 file PDF, maks 10 MB.' ) . '</div>'
					. '<div style="margin-top:1rem">' . $form->file( 'halaman_isbn' )->setLabel( 'Halaman ISBN' )
						->setHelp( '1 file PDF atau gambar, maks 10 MB.' ) . '</div>'
					. '<div style="margin-top:1rem">' . $form->file( 'bukti_bayar_buku' )->setLabel( 'Bukti Bayar Biaya Penerbitan Buku' )
						->setHelp( 'PDF, maks 10 MB.' ) . '</div>'
				) );

				/* ─── TAB 4: HAKI ─── */
				$tabs->tab( 'HAKI', 'dashicons-shield', array(
					'<div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">'
					. '<div>' . $form->text( 'judul_haki' )->setLabel( 'Judul HAKI (lengkap)' )->setAttribute( 'placeholder', 'Tulis judul pada HAKI secara lengkap' ) . '</div>'
					. '<div>' . $form->text( 'nomor_dokumen_haki' )->setLabel( 'Nomor Dokumen / Sertifikat HAKI' )->setAttribute( 'placeholder', 'EC00xxxxxxxx' ) . '</div>'
					. '</div>'
					. '<div style="margin-top:1rem">' . $form->file( 'sertifikat_haki' )->setLabel( 'Sertifikat HAKI' )
						->setHelp( 'PDF, maks 10 MB.' ) . '</div>'
						. '<div style="margin-top:1rem">' . $form->file( 'bukti_bayar_haki' )->setLabel( 'Bukti Pembayaran Biaya Penerbitan HAKI' )
						->setHelp( 'Opsional. PDF/gambar, maks 10 MB.' ) . '</div>'
					) );

				/* ─── TAB 5: Seminar ─── */
				$tabs->tab( 'Seminar', 'dashicons-megaphone', array(
					'<div style="display:grid;grid-template-columns:1fr 1fr;gap:1rem">'
					. '<div>' . $form->text( 'penyelenggara_seminar' )->setLabel( 'Penyelenggara Seminar' )->setAttribute( 'placeholder', 'Nama penyelenggara' ) . '</div>'
					. '<div>' . $form->text( 'judul_paper_seminar' )->setLabel( 'Judul Paper Seminar' )->setAttribute( 'placeholder', 'Judul paper/makalah' ) . '</div>'
					. '</div>'
					. '<div style="margin-top:1rem">' . $form->file( 'sertifikat_pemateri' )->setLabel( 'Sertifikat sebagai Pemateri Seminar' )
						->setHelp( 'PDF, maks 10 MB.' ) . '</div>'
					. '<div style="margin-top:1rem">' . $form->file( 'dokumentasi_seminar' )->setLabel( 'Dokumentasi Seminar' )
						->setHelp( 'PDF/gambar, maks 10 MB.' ) . '</div>'
				) );

				$tabs->layoutLeftEnclosed()->render();
			}
		);
} );

/* ════════════════════════════════════════════════════════════
 *  ARTIKEL ITEMS — banyak artikel per pengajuan (repeater)
 *  + kompatibilitas data lama (satu artikel di meta datar)
 * ════════════════════════════════════════════════════════════ */

/** Batas jumlah artikel dalam satu pengajuan. */
function itsi_reward_max_artikel(): int {
	return 10;
}

/** Key file yang menempel pada tiap baris artikel. */
function itsi_reward_artikel_file_keys(): array {
	return array( 'file_artikel', 'file_proposal_artikel', 'bukti_bayar' );
}

/**
 * Normalisasi satu baris artikel ke bentuk baku.
 *
 * @param mixed $raw Baris dari meta `artikel_items` / hasil normalisasi.
 * @return array{judul:string,url:string,kategori_jurnal_id:int,kategori_jurnal_name:string,file_artikel:int[],file_proposal_artikel:int[],bukti_bayar:int[]}
 */
function itsi_reward_normalize_artikel_item( $raw ): array {
	$raw = is_array( $raw ) ? $raw : array();

	$judul = isset( $raw['judul'] ) && is_string( $raw['judul'] ) ? sanitize_text_field( $raw['judul'] ) : '';
	$url   = isset( $raw['url'] ) && is_string( $raw['url'] ) ? esc_url_raw( $raw['url'] ) : '';

	$term_id = isset( $raw['kategori_jurnal_id'] ) ? absint( $raw['kategori_jurnal_id'] ) : 0;
	$nama    = '';
	if ( $term_id > 0 ) {
		$term = get_term( $term_id, 'kategori_jurnal' );
		if ( $term && ! is_wp_error( $term ) ) {
			$nama = (string) $term->name;
		} else {
			$term_id = 0;
		}
	}

	$item = array(
		'judul'                 => $judul,
		'url'                   => $url,
		'kategori_jurnal_id'    => $term_id,
		'kategori_jurnal_name'  => $nama,
	);

	foreach ( itsi_reward_artikel_file_keys() as $key ) {
		$item[ $key ] = isset( $raw[ $key ] ) ? itsi_reward_attachment_ids( $raw[ $key ] ) : array();
	}

	return $item;
}

/** Baris artikel dianggap kosong bila tak ada judul, URL, maupun file. */
function itsi_reward_artikel_item_is_empty( array $item ): bool {
	if ( '' !== (string) ( $item['judul'] ?? '' ) || '' !== (string) ( $item['url'] ?? '' ) ) {
		return false;
	}
	foreach ( itsi_reward_artikel_file_keys() as $key ) {
		if ( ! empty( $item[ $key ] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Baca seluruh artikel sebuah pengajuan.
 *
 * Sumber utama meta `artikel_items` (array multi-baris). Bila kosong → data lama
 * (meta datar judul_artikel/url_artikel/file_* + term kategori_jurnal) dibungkus
 * menjadi SATU baris. Data lama tidak dimigrasi/diubah agar tetap utuh.
 */
function itsi_reward_get_artikel_items( int $post_id ): array {
	$raw   = get_post_meta( $post_id, 'artikel_items', true );
	$items = array();

	if ( is_array( $raw ) ) {
		foreach ( $raw as $row ) {
			$item = itsi_reward_normalize_artikel_item( $row );
			if ( itsi_reward_artikel_item_is_empty( $item ) ) {
				continue;
			}
			$items[] = $item;
		}
	}

	if ( ! empty( $items ) ) {
		return $items;
	}

	// ── Fallback data lama (satu artikel) ──
	$terms = wp_get_post_terms( $post_id, 'kategori_jurnal', array( 'fields' => 'ids' ) );
	$legacy = itsi_reward_normalize_artikel_item(
		array(
			'judul'                 => (string) get_post_meta( $post_id, 'judul_artikel', true ),
			'url'                   => (string) get_post_meta( $post_id, 'url_artikel', true ),
			'kategori_jurnal_id'    => is_array( $terms ) ? (int) ( $terms[0] ?? 0 ) : 0,
			'file_artikel'          => itsi_reward_read_file_meta( $post_id, 'file_artikel' ),
			'file_proposal_artikel' => itsi_reward_read_file_meta( $post_id, 'file_proposal_artikel' ),
			'bukti_bayar'           => itsi_reward_read_file_meta( $post_id, 'bukti_bayar' ),
		)
	);

	if ( ! itsi_reward_artikel_item_is_empty( $legacy ) ) {
		$items[] = $legacy;
	}

	return $items;
}

/**
 * Simpan seluruh artikel + sinkronkan meta datar (baris pertama) & taxonomy.
 *
 * @param array $items Daftar baris (boleh mentah; dinormalisasi di sini).
 */
function itsi_reward_set_artikel_items( int $post_id, array $items ): void {
	$clean = array();
	foreach ( $items as $row ) {
		$item = itsi_reward_normalize_artikel_item( $row );
		if ( itsi_reward_artikel_item_is_empty( $item ) ) {
			continue;
		}
		$clean[] = $item;
		if ( count( $clean ) >= itsi_reward_max_artikel() ) {
			break;
		}
	}

	if ( empty( $clean ) ) {
		delete_post_meta( $post_id, 'artikel_items' );
	} else {
		update_post_meta( $post_id, 'artikel_items', $clean );
	}

	itsi_reward_sync_artikel_legacy( $post_id, $clean );
}

/**
 * Sinkron meta datar (dibaca laporan/PDF/REST lama) dari baris pertama, dan
 * pasang SEMUA kategori jurnal dari seluruh baris sebagai term post.
 */
function itsi_reward_sync_artikel_legacy( int $post_id, array $items ): void {
	$first = $items[0] ?? array();

	// Teks & URL baris pertama → meta lama.
	foreach ( array( 'judul_artikel' => 'judul', 'url_artikel' => 'url' ) as $meta_key => $item_key ) {
		$value = (string) ( $first[ $item_key ] ?? '' );
		if ( '' !== $value ) {
			update_post_meta( $post_id, $meta_key, $value );
		} else {
			delete_post_meta( $post_id, $meta_key );
		}
	}

	// File baris pertama → pola lama (single int + _ids array).
	foreach ( itsi_reward_artikel_file_keys() as $key ) {
		$ids = $first[ $key ] ?? array();
		if ( ! empty( $ids ) ) {
			itsi_reward_write_file_meta( $post_id, $key, $ids );
		} else {
			delete_post_meta( $post_id, $key );
			delete_post_meta( $post_id, $key . '_ids' );
		}
	}

	// Semua kategori jurnal dari seluruh baris.
	$term_ids = array();
	foreach ( $items as $item ) {
		$tid = (int) ( $item['kategori_jurnal_id'] ?? 0 );
		if ( $tid > 0 ) {
			$term_ids[] = $tid;
		}
	}
	$term_ids = array_values( array_unique( $term_ids ) );
	wp_set_object_terms( $post_id, $term_ids, 'kategori_jurnal' );
}

/**
 * Bentuk data artikel untuk REST (file → URL, kategori → nama).
 */
function itsi_reward_artikel_items_rest( int $post_id ): array {
	$out = array();
	foreach ( itsi_reward_get_artikel_items( $post_id ) as $item ) {
		$row = array(
			'judul'                => $item['judul'],
			'url'                  => $item['url'],
			'kategori_jurnal_id'   => (int) $item['kategori_jurnal_id'],
			'kategori_jurnal_name' => $item['kategori_jurnal_name'],
		);
		foreach ( itsi_reward_artikel_file_keys() as $key ) {
			$row[ $key ] = itsi_reward_attachment_urls( $item[ $key ] );
		}
		$out[] = $row;
	}
	return $out;
}

/**
 * Catatan read-only di tab Artikel/Jurnal: daftar file tiap baris, supaya admin
 * bisa verifikasi tanpa membuka form publik.
 */
function itsi_reward_artikel_files_note( int $post_id ): string {
	$items = itsi_reward_get_artikel_items( $post_id );
	if ( empty( $items ) ) {
		return '';
	}

	$labels = array(
		'file_artikel'          => 'File Artikel',
		'file_proposal_artikel' => 'File Proposal',
		'bukti_bayar'           => 'Bukti Bayar',
	);

	$html  = '<div style="margin-top:1rem;padding:12px 14px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px">';
	$html .= '<strong style="display:block;margin-bottom:8px">File tersimpan</strong>';
	$html .= '<ol style="margin:0;padding-left:20px">';
	foreach ( $items as $i => $item ) {
		$html .= '<li style="margin-bottom:8px">';
		$html .= '<div style="font-weight:600">' . esc_html( '' !== $item['judul'] ? $item['judul'] : 'Artikel #' . ( $i + 1 ) ) . '</div>';
		foreach ( $labels as $key => $label ) {
			$urls = itsi_reward_attachment_urls( $item[ $key ] ?? array() );
			if ( empty( $urls ) ) {
				$html .= '<div style="font-size:12px;color:#646970">' . esc_html( $label ) . ': —</div>';
				continue;
			}
			$links = array();
			foreach ( $urls as $url ) {
				$links[] = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) . '</a>';
			}
			$html .= '<div style="font-size:12px">' . esc_html( $label ) . ': ' . implode( ', ', $links ) . '</div>';
		}
		$html .= '</li>';
	}
	$html .= '</ol></div>';

	return $html;
}

/**
 * Simpan dari metabox: TypeRocket menulis ulang `artikel_items` (file = 1 ID).
 * Ambil snapshot sebelum save, lalu gabungkan kembali file multi-baris:
 *  - field file kosong / tidak berubah  → pertahankan daftar file lama
 *  - admin memilih file baru            → ganti daftar file baris tersebut
 */
add_action( 'save_post_reward_jurnal', 'itsi_reward_capture_artikel_items', 1, 1 );
function itsi_reward_capture_artikel_items( $post_id ): void {
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	// TypeRocket mengirim field sebagai tr[artikel_items] (bukan artikel_items).
	if ( ! isset( $_POST['tr']['artikel_items'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce ditangani TypeRocket.
		return;
	}
	if ( ! isset( $GLOBALS['itsi_reward_artikel_before'] ) || ! is_array( $GLOBALS['itsi_reward_artikel_before'] ) ) {
		$GLOBALS['itsi_reward_artikel_before'] = array();
	}
	$GLOBALS['itsi_reward_artikel_before'][ (int) $post_id ] = itsi_reward_get_artikel_items( (int) $post_id );
}

add_action( 'save_post_reward_jurnal', 'itsi_reward_sync_artikel_items_from_metabox', 20, 1 );
function itsi_reward_sync_artikel_items_from_metabox( $post_id ): void {
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['tr']['artikel_items'] ) || ! is_array( $_POST['tr']['artikel_items'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return;
	}

	$before = $GLOBALS['itsi_reward_artikel_before'][ (int) $post_id ] ?? array();
	$rows   = get_post_meta( (int) $post_id, 'artikel_items', true );
	$rows   = is_array( $rows ) ? $rows : array();

	foreach ( $rows as $i => $row ) {
		$row  = is_array( $row ) ? $row : array();
		$prev = is_array( $before[ $i ] ?? null ) ? $before[ $i ] : array();

		foreach ( itsi_reward_artikel_file_keys() as $key ) {
			$new = isset( $row[ $key ] ) ? itsi_reward_attachment_ids( $row[ $key ] ) : array();
			$old = isset( $prev[ $key ] ) ? $prev[ $key ] : array();

			if ( empty( $new ) || ( ! empty( $old ) && (int) $new[0] === (int) $old[0] ) ) {
				$rows[ $i ][ $key ] = $old; // tidak diganti → jangan hilangkan multi-file.
			} else {
				$rows[ $i ][ $key ] = $new;
			}
		}
	}

	itsi_reward_set_artikel_items( (int) $post_id, $rows );
}

/* ════════════════════════════════════════════════════════════
 *  REST — expose meta fields
 * ════════════════════════════════════════════════════════════ */

add_action( 'rest_api_init', 'itsi_reward_register_rest_fields' );

function itsi_reward_register_rest_fields() {

	$text_fields = array(
		'nama_dosen', 'no_whatsapp', 'judul_artikel', 'judul_buku',
		'judul_haki', 'nomor_dokumen_haki', 'penyelenggara_seminar', 'judul_paper_seminar',
	);
	$url_fields = array( 'url_artikel', 'url_buku' );
	$select_fields = array( 'jenis_reward' );
	$file_fields = array(
		'file_artikel', 'file_proposal_artikel', 'bukti_bayar', 'cover_depan_buku',
		'halaman_isbn', 'bukti_bayar_buku', 'sertifikat_haki', 'bukti_bayar_haki', 'sertifikat_pemateri', 'dokumentasi_seminar',
	);

	foreach ( $text_fields as $field ) {
		register_rest_field( 'reward_jurnal', $field, array(
			'get_callback'    => fn( $post ) => get_post_meta( $post['id'], $field, true ),
			'update_callback' => function ( $value, $post ) use ( $field ) {
				if ( ! current_user_can( 'edit_post', $post->ID ) ) { return false; }
				update_post_meta( $post->ID, $field, is_string( $value ) ? sanitize_text_field( $value ) : '' );
				return true;
			},
			'schema' => array( 'type' => 'string', 'description' => 'Meta: ' . $field, 'context' => array( 'view', 'edit' ) ),
		) );
	}

	foreach ( $url_fields as $field ) {
		register_rest_field( 'reward_jurnal', $field, array(
			'get_callback'    => fn( $post ) => get_post_meta( $post['id'], $field, true ),
			'update_callback' => function ( $value, $post ) use ( $field ) {
				if ( ! current_user_can( 'edit_post', $post->ID ) ) { return false; }
				update_post_meta( $post->ID, $field, is_string( $value ) ? esc_url_raw( $value ) : '' );
				return true;
			},
			'schema' => array( 'type' => 'string', 'description' => 'Meta (URL): ' . $field, 'context' => array( 'view', 'edit' ) ),
		) );
	}

	foreach ( $select_fields as $field ) {
		register_rest_field( 'reward_jurnal', $field, array(
			'get_callback'    => fn( $post ) => get_post_meta( $post['id'], $field, true ),
			'update_callback' => function ( $value, $post ) use ( $field ) {
				if ( ! current_user_can( 'edit_post', $post->ID ) ) { return false; }
				update_post_meta( $post->ID, $field, is_string( $value ) ? sanitize_text_field( $value ) : '' );
				return true;
			},
			'schema' => array( 'type' => 'string', 'description' => 'Meta (select): ' . $field, 'context' => array( 'view', 'edit' ) ),
		) );
	}

	foreach ( $file_fields as $field ) {
		register_rest_field( 'reward_jurnal', $field, array(
			'get_callback'    => fn( $post ) => itsi_reward_attachment_urls( itsi_reward_read_file_meta( $post['id'], $field ) ),
			'update_callback' => function ( $value, $post ) use ( $field ) {
				if ( ! current_user_can( 'edit_post', $post->ID ) ) { return false; }
				return itsi_reward_write_file_meta( $post->ID, $field, $value );
			},
			'schema' => array( 'type' => 'array', 'description' => 'Meta (file URLs): ' . $field, 'context' => array( 'view', 'edit' ) ),
		) );
	}

	// Artikel / Jurnal multi-baris (repeater). Data lama (satu artikel di meta
	// datar) otomatis dibungkus menjadi satu baris oleh itsi_reward_get_artikel_items().
	register_rest_field( 'reward_jurnal', 'artikel_items', array(
		'get_callback' => fn( $post ) => itsi_reward_artikel_items_rest( (int) $post['id'] ),
		'schema'       => array( 'type' => 'array', 'description' => 'Daftar artikel/jurnal (multi-baris, file = URL)', 'context' => array( 'view', 'edit' ) ),
	) );

	// Kategori reward = taxonomy (dinamis). Expose nama term untuk tampilan SPA.
	$reward_taxonomies = array(
		'kategori_jurnal'  => 'Kategori Jurnal',
		'kategori_buku'    => 'Kategori Buku',
		'kategori_haki'    => 'Kategori HAKI',
		'kategori_seminar' => 'Kategori Seminar',
	);
	foreach ( $reward_taxonomies as $tax => $desc ) {
		register_rest_field( 'reward_jurnal', $tax . '_names', array(
			'get_callback' => function ( $post ) use ( $tax ) {
				$terms = wp_get_post_terms( $post['id'], $tax, array( 'fields' => 'names' ) );
				return is_wp_error( $terms ) ? array() : $terms;
			},
			'schema' => array( 'type' => 'array', 'description' => $desc . ' (names)', 'context' => array( 'view' ) ),
		) );
	}

	// Nomor registrasi + status alur — read-only untuk halaman detail SPA.
	register_rest_field( 'reward_jurnal', 'reg_no', array(
		'get_callback' => fn( $post ) => (string) get_post_meta( $post['id'], '_reg_no', true ),
		'schema'       => array( 'type' => 'string', 'description' => 'Meta: _reg_no', 'context' => array( 'view' ) ),
	) );
	register_rest_field( 'reward_jurnal', 'alur_status', array(
		'get_callback' => fn( $post ) => (string) get_post_meta( $post['id'], '_status', true ),
		'schema'       => array( 'type' => 'string', 'description' => 'Meta: _status', 'context' => array( 'view' ) ),
	) );
}

/* ════════════════════════════════════════════════════════════
 *  HELPERS — file meta (mirror pola hibah, prefix itsi_reward_)
 * ════════════════════════════════════════════════════════════ */

function itsi_reward_attachment_ids( $value ) {
	if ( empty( $value ) ) { return array(); }

	if ( is_numeric( $value ) ) {
		$ids = array( (int) $value );
	} elseif ( is_string( $value ) && '' !== trim( $value ) ) {
		if ( is_numeric( trim( $value ) ) ) {
			$ids = array( (int) trim( $value ) );
		} else {
			$ids = array();
			foreach ( array_filter( array_map( 'trim', explode( ',', $value ) ) ) as $piece ) {
				if ( is_numeric( $piece ) ) {
					$ids[] = (int) $piece;
				} else {
					$att = attachment_url_to_postid( $piece );
					if ( $att ) { $ids[] = $att; }
				}
			}
		}
	} elseif ( is_array( $value ) ) {
		$ids = array();
		foreach ( $value as $item ) {
			if ( is_numeric( $item ) ) {
				$ids[] = (int) $item;
			} elseif ( is_string( $item ) && '' !== trim( $item ) ) {
				if ( is_numeric( trim( $item ) ) ) {
					$ids[] = (int) trim( $item );
				} else {
					$att = attachment_url_to_postid( trim( $item ) );
					if ( $att ) { $ids[] = $att; }
				}
			}
		}
	} else {
		return array();
	}

	return array_values( array_unique( array_filter( $ids, fn( $id ) => (int) $id > 0 ) ) );
}

function itsi_reward_attachment_urls( $value ) {
	$ids = itsi_reward_attachment_ids( $value );
	$urls = array();
	foreach ( $ids as $id ) {
		$src = wp_get_attachment_url( (int) $id );
		if ( $src ) { $urls[] = $src; }
	}
	return array_values( $urls );
}

/**
 * Baca meta file: {key}_ids (multi) dulu, fallback {key} (single int).
 *
 * @return array Normalized attachment IDs.
 */
function itsi_reward_read_file_meta( $post_id, $key ) {
	$ids_meta = get_post_meta( $post_id, $key . '_ids', true );
	if ( ! empty( $ids_meta ) ) {
		return itsi_reward_attachment_ids( $ids_meta );
	}

	$main = get_post_meta( $post_id, $key, true );
	if ( ! empty( $main ) ) {
		return itsi_reward_attachment_ids( $main );
	}

	return array();
}

/**
 * Tulis meta file: {key} = int pertama (metabox), {key}_ids = array lengkap.
 *
 * @return bool
 */
function itsi_reward_write_file_meta( $post_id, $key, $value ) {
	$ids = itsi_reward_attachment_ids( $value );

	if ( empty( $ids ) ) {
		delete_post_meta( $post_id, $key );
		delete_post_meta( $post_id, $key . '_ids' );
		return true;
	}

	update_post_meta( $post_id, $key, (int) $ids[0] );
	update_post_meta( $post_id, $key . '_ids', array_map( 'intval', $ids ) );

	return true;
}