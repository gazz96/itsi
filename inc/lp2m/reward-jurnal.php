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
 *   Artikel/Jurnal  : artikel_items[]   (REPEATER — boleh lebih dari satu)
 *   Buku            : buku_items[]      (REPEATER)
 *   HAKI            : haki_items[]      (REPEATER)
 *   Seminar         : seminar_items[]   (REPEATER, opsional)
 *
 * Tiap baris menyimpan teks + kategori (term taxonomy) + file. Definisi kolom
 * per seksi ada di itsi_reward_sections() (meta, taxonomy, peta teks, daftar
 * file, field wajib) sehingga metabox, receiver, REST, dan laporan memakai satu
 * sumber konfigurasi.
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

				/* ─── TAB 2-5: repeater per seksi karya ─── */

				// Pengajuan lama menyimpan SATU baris di meta datar. Seed repeater
				// dari data lama (sekali) agar admin melihat isinya dan tidak hilang
				// saat menyimpan. Meta datar lama TIDAK dihapus.
				foreach ( itsi_reward_section_kinds() as $kind ) {
					$cfg = itsi_reward_section( $kind );
					if ( $post_id > 0 && ! metadata_exists( 'post', $post_id, (string) $cfg['meta'] ) ) {
						$legacy_items = itsi_reward_get_items( $kind, $post_id );
						if ( ! empty( $legacy_items ) ) {
							update_post_meta( $post_id, (string) $cfg['meta'], $legacy_items );
						}
					}
				}

				// Opsi kategori = term taxonomy dinamis.
				$cat_opts = function ( string $tax ): array {
					$opts  = array( '— Pilih kategori —' => '' );
					$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) );
					if ( ! is_wp_error( $terms ) ) {
						foreach ( $terms as $term ) {
							$opts[ $term->name ] = (string) $term->term_id;
						}
					}
					return $opts;
				};

				// Repeater satu seksi: teks/select/file dibangun dari daftar field.
				$build_repeater = function ( string $kind, string $label, string $help, array $fields ) use ( $form, $cat_opts ) {
					$built = array();
					foreach ( $fields as $field ) {
						list( $type, $name, $field_label, $placeholder ) = array_pad( $field, 4, '' );
						if ( 'select' === $type ) {
							$cfg     = itsi_reward_section( $kind );
							$built[] = $form->select( $name )
								->setLabel( $field_label )
								->setOptions( $cat_opts( (string) $cfg['taxonomy'] ) )
								->setAttribute( 'style', 'width:100%' );
						} elseif ( 'file' === $type ) {
							$built[] = $form->file( $name )
								->setLabel( $field_label )
								->setHelp( 'PDF/gambar, maks 10 MB. Kosongkan bila tidak diganti.' );
						} else {
							$built[] = $form->text( $name )
								->setLabel( $field_label )
								->setAttribute( 'placeholder', $placeholder );
						}
					}

					return $form->repeater( itsi_reward_section( $kind )['meta'] )
						->setLabel( $label )
						->setHelp( $help )
						->setFields( $built );
				};

				/* ─── TAB 2: Artikel / Jurnal ─── */
				$tabs->tab( 'Artikel / Jurnal', 'dashicons-media-document', array(
					'<div style="margin-bottom:1rem">' . $build_repeater(
						'artikel',
						'Daftar Artikel / Jurnal',
						'Boleh lebih dari satu artikel — klik "Add New" untuk menambah baris. File bisa diganti dari sini (1 file per baris); unggahan multi-file (sampai 5 PDF) dari formulir publik tetap tersimpan bila tidak diganti.',
						array(
							array( 'text', 'judul', 'Judul Artikel', 'Judul lengkap artikel' ),
							array( 'text', 'url', 'URL Artikel', 'https://doi.org/...' ),
							array( 'select', 'kategori_jurnal_id', 'Kategori Jurnal' ),
							array( 'file', 'file_artikel', 'File Artikel (1 file)' ),
							array( 'file', 'file_proposal_artikel', 'File Proposal Penelitian (1 file)' ),
							array( 'file', 'bukti_bayar', 'Bukti Bayar (opsional)' ),
						)
					) . '</div>'
					. itsi_reward_items_note( 'artikel', $post_id )
				) );

				/* ─── TAB 3: Buku ─── */
				$tabs->tab( 'Buku', 'dashicons-book', array(
					'<div style="margin-bottom:1rem">' . $build_repeater(
						'buku',
						'Daftar Buku',
						'Boleh lebih dari satu buku — klik "Add New" untuk menambah baris.',
						array(
							array( 'text', 'judul', 'Judul Buku', 'Judul lengkap buku' ),
							array( 'text', 'url', 'URL Buku', 'https://...' ),
							array( 'select', 'kategori_buku_id', 'Kategori Buku' ),
							array( 'file', 'cover_depan_buku', 'Cover Depan Buku (1 file)' ),
							array( 'file', 'halaman_isbn', 'Halaman ISBN (1 file)' ),
							array( 'file', 'bukti_bayar_buku', 'Bukti Bayar Penerbitan (opsional)' ),
						)
					) . '</div>'
					. itsi_reward_items_note( 'buku', $post_id )
				) );

				/* ─── TAB 4: HAKI ─── */
				$tabs->tab( 'HAKI', 'dashicons-shield', array(
					'<div style="margin-bottom:1rem">' . $build_repeater(
						'haki',
						'Daftar HAKI',
						'Boleh lebih dari satu HAKI — klik "Add New" untuk menambah baris.',
						array(
							array( 'text', 'judul', 'Judul HAKI (lengkap)', 'Tulis judul pada HAKI secara lengkap' ),
							array( 'text', 'nomor_dokumen', 'Nomor Dokumen / Sertifikat', 'EC00xxxxxxxx' ),
							array( 'select', 'kategori_haki_id', 'Kategori HAKI' ),
							array( 'file', 'sertifikat_haki', 'Sertifikat HAKI (1 file)' ),
							array( 'file', 'bukti_bayar_haki', 'Bukti Bayar Penerbitan (opsional)' ),
						)
					) . '</div>'
					. itsi_reward_items_note( 'haki', $post_id )
				) );

				/* ─── TAB 5: Seminar ─── */
				$tabs->tab( 'Seminar', 'dashicons-megaphone', array(
					'<div style="margin-bottom:1rem">' . $build_repeater(
						'seminar',
						'Daftar Seminar',
						'Opsional. Boleh lebih dari satu seminar — klik "Add New" untuk menambah baris.',
						array(
							array( 'text', 'penyelenggara', 'Penyelenggara Seminar', 'Nama penyelenggara' ),
							array( 'text', 'judul_paper', 'Judul Paper Seminar', 'Judul paper/makalah' ),
							array( 'select', 'kategori_seminar_id', 'Kategori Seminar' ),
							array( 'file', 'sertifikat_pemateri', 'Sertifikat sebagai Pemateri (1 file)' ),
							array( 'file', 'dokumentasi_seminar', 'Dokumentasi Seminar (1 file)' ),
						)
					) . '</div>'
					. itsi_reward_items_note( 'seminar', $post_id )
				) );

				$tabs->layoutLeftEnclosed()->render();
			}
		);
} );

/* ════════════════════════════════════════════════════════════
 *  SECTION ITEMS — banyak baris per seksi (artikel/buku/haki/seminar)
 *  + kompatibilitas data lama (satu baris di meta datar)
 * ════════════════════════════════════════════════════════════ */

/**
 * Konfigurasi tiap seksi karya: meta penyimpan array, taxonomy kategori, peta
 * teks (key baris => meta datar lama), daftar file, dan status wajib.
 *
 * @return array<string,array>
 */
function itsi_reward_sections(): array {
	static $cfg = null;
	if ( is_array( $cfg ) ) {
		return $cfg;
	}

	$cfg = array(
		'artikel' => array(
			'label'          => 'Artikel / Jurnal',
			'meta'           => 'artikel_items',
			'taxonomy'       => 'kategori_jurnal',
			'text'           => array(
				'judul' => 'judul_artikel',
				'url'   => 'url_artikel',
			),
			'title_key'      => 'judul',
			'required_text'  => array( 'judul' => 'Judul artikel', 'url' => 'URL artikel' ),
			'files'          => array( 'file_artikel', 'file_proposal_artikel', 'bukti_bayar' ),
			'required_files' => array( 'file_artikel', 'file_proposal_artikel' ),
			'file_labels'    => array(
				'file_artikel'          => 'File Artikel',
				'file_proposal_artikel' => 'File Proposal',
				'bukti_bayar'           => 'Bukti Bayar',
			),
			'slots'          => array(
				'file_artikel'          => 'artikel',
				'file_proposal_artikel' => 'proposal',
				'bukti_bayar'           => 'bukti',
			),
			'required'       => true,
		),
		'buku'    => array(
			'label'          => 'Buku',
			'meta'           => 'buku_items',
			'taxonomy'       => 'kategori_buku',
			'text'           => array(
				'judul' => 'judul_buku',
				'url'   => 'url_buku',
			),
			'title_key'      => 'judul',
			'required_text'  => array( 'judul' => 'Judul buku', 'url' => 'URL buku' ),
			'files'          => array( 'cover_depan_buku', 'halaman_isbn', 'bukti_bayar_buku' ),
			'required_files' => array( 'cover_depan_buku', 'halaman_isbn' ),
			'file_labels'    => array(
				'cover_depan_buku' => 'Cover Depan Buku',
				'halaman_isbn'     => 'Halaman ISBN',
				'bukti_bayar_buku' => 'Bukti Bayar Penerbitan',
			),
			'slots'          => array(
				'cover_depan_buku' => 'cover',
				'halaman_isbn'     => 'isbn',
				'bukti_bayar_buku' => 'bukti',
			),
			'required'       => true,
		),
		'haki'    => array(
			'label'          => 'HAKI',
			'meta'           => 'haki_items',
			'taxonomy'       => 'kategori_haki',
			'text'           => array(
				'judul'          => 'judul_haki',
				'nomor_dokumen'  => 'nomor_dokumen_haki',
			),
			'title_key'      => 'judul',
			'required_text'  => array( 'judul' => 'Judul HAKI', 'nomor_dokumen' => 'Nomor dokumen/sertifikat HAKI' ),
			'files'          => array( 'sertifikat_haki', 'bukti_bayar_haki' ),
			'required_files' => array( 'sertifikat_haki' ),
			'file_labels'    => array(
				'sertifikat_haki'  => 'Sertifikat HAKI',
				'bukti_bayar_haki' => 'Bukti Bayar Penerbitan',
			),
			'slots'          => array(
				'sertifikat_haki'  => 'sertifikat',
				'bukti_bayar_haki' => 'bukti',
			),
			'required'       => true,
		),
		'seminar' => array(
			'label'          => 'Seminar',
			'meta'           => 'seminar_items',
			'taxonomy'       => 'kategori_seminar',
			'text'           => array(
				'penyelenggara' => 'penyelenggara_seminar',
				'judul_paper'   => 'judul_paper_seminar',
			),
			'title_key'      => 'judul_paper',
			'required_text'  => array(),
			'files'          => array( 'sertifikat_pemateri', 'dokumentasi_seminar' ),
			'required_files' => array(),
			'file_labels'    => array(
				'sertifikat_pemateri' => 'Sertifikat Pemateri',
				'dokumentasi_seminar' => 'Dokumentasi Seminar',
			),
			'slots'          => array(
				'sertifikat_pemateri' => 'sertifikat',
				'dokumentasi_seminar' => 'dokumentasi',
			),
			'required'       => false,
		),
	);

	return $cfg;
}

/** Konfigurasi satu seksi (atau array kosong bila jenis tidak dikenal). */
function itsi_reward_section( string $kind ): array {
	$all = itsi_reward_sections();
	return $all[ $kind ] ?? array();
}

/** Daftar jenis seksi yang dikenal. */
function itsi_reward_section_kinds(): array {
	return array_keys( itsi_reward_sections() );
}

/** Batas jumlah baris per seksi dalam satu pengajuan. */
function itsi_reward_max_items(): int {
	return 10;
}

/** Alias lama (dipakai receiver & wizard artikel). */
function itsi_reward_max_artikel(): int {
	return itsi_reward_max_items();
}

/** Key file milik satu seksi. */
function itsi_reward_file_keys( string $kind ): array {
	$cfg = itsi_reward_section( $kind );
	return $cfg['files'] ?? array();
}

/** Alias lama: key file seksi artikel. */
function itsi_reward_artikel_file_keys(): array {
	return itsi_reward_file_keys( 'artikel' );
}

/**
 * Normalisasi satu baris seksi ke bentuk baku.
 *
 * Teks di-sanitize sesuai peta config, kategori di-resolve ke term (nama ikut
 * disimpan untuk tampilan), dan setiap file dinormalisasi menjadi array ID.
 */
function itsi_reward_normalize_item( string $kind, $raw ): array {
	$cfg = itsi_reward_section( $kind );
	$raw = is_array( $raw ) ? $raw : array();
	$item = array();

	foreach ( (array) ( $cfg['text'] ?? array() ) as $item_key => $legacy_key ) {
		$value = isset( $raw[ $item_key ] ) && is_string( $raw[ $item_key ] ) ? $raw[ $item_key ] : '';
		$item[ $item_key ] = ( 'url' === $item_key ) ? esc_url_raw( $value ) : sanitize_text_field( $value );
	}

	$tax     = (string) ( $cfg['taxonomy'] ?? '' );
	$term_id = isset( $raw[ $tax . '_id' ] ) ? absint( $raw[ $tax . '_id' ] ) : 0;
	$nama    = '';
	if ( $term_id > 0 && '' !== $tax ) {
		$term = get_term( $term_id, $tax );
		if ( $term && ! is_wp_error( $term ) ) {
			$nama = (string) $term->name;
		} else {
			$term_id = 0;
		}
	}
	$item[ $tax . '_id' ]   = $term_id;
	$item[ $tax . '_name' ] = $nama;

	foreach ( itsi_reward_file_keys( $kind ) as $key ) {
		$item[ $key ] = isset( $raw[ $key ] ) ? itsi_reward_attachment_ids( $raw[ $key ] ) : array();
	}

	return $item;
}

/** Baris dianggap kosong bila tak ada teks terisi dan tak ada file. */
function itsi_reward_item_is_empty( string $kind, array $item ): bool {
	$cfg = itsi_reward_section( $kind );
	foreach ( array_keys( (array) ( $cfg['text'] ?? array() ) ) as $item_key ) {
		if ( '' !== (string) ( $item[ $item_key ] ?? '' ) ) {
			return false;
		}
	}
	foreach ( itsi_reward_file_keys( $kind ) as $key ) {
		if ( ! empty( $item[ $key ] ) ) {
			return false;
		}
	}
	return true;
}

/** Judul tampilan satu baris (seminar: judul paper, fallback penyelenggara). */
function itsi_reward_item_title( string $kind, array $item, int $index = 0 ): string {
	$cfg = itsi_reward_section( $kind );
	$key = (string) ( $cfg['title_key'] ?? 'judul' );
	$out = trim( (string) ( $item[ $key ] ?? '' ) );
	if ( '' === $out && 'seminar' === $kind ) {
		$out = trim( (string) ( $item['penyelenggara'] ?? '' ) );
	}
	if ( '' === $out ) {
		$out = ( $cfg['label'] ?? ucfirst( $kind ) ) . ' #' . ( $index + 1 );
	}
	return $out;
}

/**
 * Baca seluruh baris satu seksi.
 *
 * Sumber utama meta array (`artikel_items`, `buku_items`, `haki_items`,
 * `seminar_items`). Bila kosong → data lama (meta datar + term kategori)
 * dibungkus menjadi SATU baris. Data lama tidak diubah.
 */
function itsi_reward_get_items( string $kind, int $post_id ): array {
	$cfg = itsi_reward_section( $kind );
	if ( empty( $cfg ) ) {
		return array();
	}

	$items = array();
	$raw   = get_post_meta( $post_id, (string) $cfg['meta'], true );
	if ( is_array( $raw ) ) {
		foreach ( $raw as $row ) {
			$item = itsi_reward_normalize_item( $kind, $row );
			if ( itsi_reward_item_is_empty( $kind, $item ) ) {
				continue;
			}
			$items[] = $item;
		}
	}
	if ( ! empty( $items ) ) {
		return $items;
	}

	// ── Fallback data lama (satu baris di meta datar) ──
	$tax   = (string) $cfg['taxonomy'];
	$terms = wp_get_post_terms( $post_id, $tax, array( 'fields' => 'ids' ) );

	$legacy_raw = array( $tax . '_id' => is_array( $terms ) ? (int) ( $terms[0] ?? 0 ) : 0 );
	foreach ( (array) $cfg['text'] as $item_key => $legacy_key ) {
		$legacy_raw[ $item_key ] = (string) get_post_meta( $post_id, $legacy_key, true );
	}
	foreach ( itsi_reward_file_keys( $kind ) as $key ) {
		$legacy_raw[ $key ] = itsi_reward_read_file_meta( $post_id, $key );
	}

	$legacy = itsi_reward_normalize_item( $kind, $legacy_raw );
	if ( ! itsi_reward_item_is_empty( $kind, $legacy ) ) {
		$items[] = $legacy;
	}

	return $items;
}

/**
 * Simpan seluruh baris satu seksi + sinkronkan meta datar (baris pertama) dan
 * seluruh kategori dari semua baris sebagai term.
 */
function itsi_reward_set_items( string $kind, int $post_id, array $items ): void {
	$cfg = itsi_reward_section( $kind );
	if ( empty( $cfg ) ) {
		return;
	}

	$clean = array();
	foreach ( $items as $row ) {
		$item = itsi_reward_normalize_item( $kind, $row );
		if ( itsi_reward_item_is_empty( $kind, $item ) ) {
			continue;
		}
		$clean[] = $item;
		if ( count( $clean ) >= itsi_reward_max_items() ) {
			break;
		}
	}

	if ( empty( $clean ) ) {
		delete_post_meta( $post_id, (string) $cfg['meta'] );
	} else {
		update_post_meta( $post_id, (string) $cfg['meta'], $clean );
	}

	itsi_reward_sync_legacy( $kind, $post_id, $clean );
}

/** Sinkron meta datar (dibaca laporan/PDF/REST lama) dari baris pertama + term. */
function itsi_reward_sync_legacy( string $kind, int $post_id, array $items ): void {
	$cfg   = itsi_reward_section( $kind );
	$first = $items[0] ?? array();

	foreach ( (array) ( $cfg['text'] ?? array() ) as $item_key => $legacy_key ) {
		$value = (string) ( $first[ $item_key ] ?? '' );
		if ( '' !== $value ) {
			update_post_meta( $post_id, $legacy_key, $value );
		} else {
			delete_post_meta( $post_id, $legacy_key );
		}
	}

	foreach ( itsi_reward_file_keys( $kind ) as $key ) {
		$ids = $first[ $key ] ?? array();
		if ( ! empty( $ids ) ) {
			itsi_reward_write_file_meta( $post_id, $key, $ids );
		} else {
			delete_post_meta( $post_id, $key );
			delete_post_meta( $post_id, $key . '_ids' );
		}
	}

	$tax      = (string) $cfg['taxonomy'];
	$term_ids = array();
	foreach ( $items as $item ) {
		$tid = (int) ( $item[ $tax . '_id' ] ?? 0 );
		if ( $tid > 0 ) {
			$term_ids[] = $tid;
		}
	}
	wp_set_object_terms( $post_id, array_values( array_unique( $term_ids ) ), $tax );
}

/** Bentuk data satu seksi untuk REST (file → URL, kategori → nama). */
function itsi_reward_items_rest( string $kind, int $post_id ): array {
	$cfg = itsi_reward_section( $kind );
	$tax = (string) ( $cfg['taxonomy'] ?? '' );
	$out = array();

	foreach ( itsi_reward_get_items( $kind, $post_id ) as $item ) {
		$row = array();
		foreach ( array_keys( (array) ( $cfg['text'] ?? array() ) ) as $item_key ) {
			$row[ $item_key ] = (string) ( $item[ $item_key ] ?? '' );
		}
		$row[ $tax . '_id' ]   = (int) ( $item[ $tax . '_id' ] ?? 0 );
		$row[ $tax . '_name' ] = (string) ( $item[ $tax . '_name' ] ?? '' );
		foreach ( itsi_reward_file_keys( $kind ) as $key ) {
			$row[ $key ] = itsi_reward_attachment_urls( $item[ $key ] );
		}
		$out[] = $row;
	}

	return $out;
}

/** Catatan read-only di tab metabox: daftar file tiap baris. */
function itsi_reward_items_note( string $kind, int $post_id ): string {
	$cfg   = itsi_reward_section( $kind );
	$items = itsi_reward_get_items( $kind, $post_id );
	if ( empty( $items ) || empty( $cfg ) ) {
		return '';
	}

	$html  = '<div style="margin-top:1rem;padding:12px 14px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px">';
	$html .= '<strong style="display:block;margin-bottom:8px">File tersimpan</strong>';
	$html .= '<ol style="margin:0;padding-left:20px">';
	foreach ( $items as $i => $item ) {
		$html .= '<li style="margin-bottom:8px">';
		$html .= '<div style="font-weight:600">' . esc_html( itsi_reward_item_title( $kind, $item, (int) $i ) ) . '</div>';
		foreach ( (array) $cfg['file_labels'] as $key => $label ) {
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
 * Simpan dari metabox. TypeRocket menulis ulang meta array tiap seksi dengan
 * file = 1 ID (dan `null` bila baris punya banyak file, karena file() men-cast
 * array). Snapshot diambil sebelum save, lalu file digabung per indeks:
 *  - field kosong / sama dengan file lama → pertahankan daftar file lama
 *  - admin memilih file baru               → ganti daftar file baris tersebut
 */
add_action( 'save_post_reward_jurnal', 'itsi_reward_capture_items', 1, 1 );
function itsi_reward_capture_items( $post_id ): void {
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['tr'] ) || ! is_array( $_POST['tr'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce ditangani TypeRocket.
		return;
	}
	if ( ! isset( $GLOBALS['itsi_reward_items_before'] ) || ! is_array( $GLOBALS['itsi_reward_items_before'] ) ) {
		$GLOBALS['itsi_reward_items_before'] = array();
	}
	foreach ( itsi_reward_section_kinds() as $kind ) {
		$cfg = itsi_reward_section( $kind );
		if ( ! isset( $_POST['tr'][ $cfg['meta'] ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			continue;
		}
		$GLOBALS['itsi_reward_items_before'][ (int) $post_id ][ $kind ] = itsi_reward_get_items( $kind, (int) $post_id );
	}
}

add_action( 'save_post_reward_jurnal', 'itsi_reward_sync_items_from_metabox', 20, 1 );
function itsi_reward_sync_items_from_metabox( $post_id ): void {
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['tr'] ) || ! is_array( $_POST['tr'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return;
	}

	foreach ( itsi_reward_section_kinds() as $kind ) {
		$cfg = itsi_reward_section( $kind );
		if ( ! isset( $_POST['tr'][ $cfg['meta'] ] ) || ! is_array( $_POST['tr'][ $cfg['meta'] ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			continue;
		}

		$before = $GLOBALS['itsi_reward_items_before'][ (int) $post_id ][ $kind ] ?? array();
		$rows   = get_post_meta( (int) $post_id, (string) $cfg['meta'], true );
		$rows   = is_array( $rows ) ? $rows : array();

		foreach ( $rows as $i => $row ) {
			$row  = is_array( $row ) ? $row : array();
			$prev = is_array( $before[ $i ] ?? null ) ? $before[ $i ] : array();

			foreach ( itsi_reward_file_keys( $kind ) as $key ) {
				$new = isset( $row[ $key ] ) ? itsi_reward_attachment_ids( $row[ $key ] ) : array();
				$old = isset( $prev[ $key ] ) ? $prev[ $key ] : array();

				if ( empty( $new ) || ( ! empty( $old ) && (int) $new[0] === (int) $old[0] ) ) {
					$rows[ $i ][ $key ] = $old;
				} else {
					$rows[ $i ][ $key ] = $new;
				}
			}
		}

		itsi_reward_set_items( $kind, (int) $post_id, $rows );
	}
}

/* ── Wrapper lama (nama fungsi artikel dipakai laporan & detail SPA) ── */

function itsi_reward_normalize_artikel_item( $raw ): array {
	return itsi_reward_normalize_item( 'artikel', $raw );
}

function itsi_reward_artikel_item_is_empty( array $item ): bool {
	return itsi_reward_item_is_empty( 'artikel', $item );
}

function itsi_reward_get_artikel_items( int $post_id ): array {
	return itsi_reward_get_items( 'artikel', $post_id );
}

function itsi_reward_set_artikel_items( int $post_id, array $items ): void {
	itsi_reward_set_items( 'artikel', $post_id, $items );
}

function itsi_reward_sync_artikel_legacy( int $post_id, array $items ): void {
	itsi_reward_sync_legacy( 'artikel', $post_id, $items );
}

function itsi_reward_artikel_items_rest( int $post_id ): array {
	return itsi_reward_items_rest( 'artikel', $post_id );
}

function itsi_reward_artikel_files_note( int $post_id ): string {
	return itsi_reward_items_note( 'artikel', $post_id );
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

	// Data multi-baris tiap seksi (repeater). Data lama (satu baris di meta
	// datar) otomatis dibungkus menjadi satu baris oleh itsi_reward_get_items().
	foreach ( itsi_reward_sections() as $kind => $section_cfg ) {
		$field  = str_replace( '_items', '', (string) $section_cfg['meta'] ) . '_items';
		$label  = (string) $section_cfg['label'];
		register_rest_field( 'reward_jurnal', $field, array(
			'get_callback' => fn( $post ) => itsi_reward_items_rest( $kind, (int) $post['id'] ),
			'schema'       => array( 'type' => 'array', 'description' => 'Daftar ' . $label . ' (multi-baris, file = URL)', 'context' => array( 'view', 'edit' ) ),
		) );
	}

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