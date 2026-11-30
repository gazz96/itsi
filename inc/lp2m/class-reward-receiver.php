<?php
/**
 * LP2M Reward Receiver — public submission endpoint for Reward Jurnal.
 *
 * Accepts POST /lp2m/v1/reward-jurnal (multipart/form-data) and stores each
 * submission as a `reward_jurnal` post + meta + taxonomy terms + uploaded file
 * attachments. Categories are read from the dynamic taxonomies
 * (kategori_jurnal / kategori_buku / kategori_haki / kategori_seminar).
 *
 * @package itsi
 */

defined( 'ABSPATH' ) || exit;

class ITSI_LP2M_Reward_Receiver {

	/** Batas ukuran file upload (byte) — 10 MB per file. */
	public const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;

	/** Jenis karya yang diperbolehkan. */
	public const JENIS_REWARD = array( 'artikel', 'buku', 'haki', 'seminar' );

	/** Batas submit per IP per window (menit & jumlah). */
	private const RATE_LIMIT_COUNT = 5;
	private const RATE_LIMIT_MINUTES = 15;

	/**
	 * Batas total berkas per kiriman — dibatasi `max_file_uploads` PHP karena
	 * berkas di atas batas itu DIBUANG diam-diam oleh PHP sebelum sampai ke WP.
	 */
	public static function max_total_uploads(): int {
		$ini = (int) ini_get( 'max_file_uploads' );
		if ( $ini <= 0 ) {
			$ini = 20;
		}
		return max( 1, min( $ini, 50 ) );
	}

	/** Tipe MIME gambar yang diizinkan (untuk field pdf/image). */
	private const IMAGE_MIMES = array( 'image/jpeg', 'image/png' );

	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			'lp2m/v1',
			'/reward-jurnal',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_submit' ),
				'permission_callback' => array( $this, 'check_rate_limit' ),
			)
		);

		register_rest_route(
			'lp2m/v1',
			'/reward-jurnal/categories',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_categories' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'lp2m/v1',
			'/reward-jurnal/period',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_period' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** Rate limit sederhana per IP lewat transient. */
	public function check_rate_limit( \WP_REST_Request $request ): bool|\WP_Error {
		$ip    = (string) ( $_SERVER['REMOTE_ADDR'] ?? 'unknown' );
		$key   = 'lp2m_reward_rl_' . md5( $ip );
		$count = (int) get_transient( $key );

		if ( $count >= self::RATE_LIMIT_COUNT ) {
			return new \WP_Error( 'rate_limited', 'Terlalu banyak pengajuan. Coba lagi nanti.', array( 'status' => 429 ) );
		}

		set_transient( $key, $count + 1, self::RATE_LIMIT_MINUTES * MINUTE_IN_SECONDS );
		return true;
	}

	/** Kategori dinamis + pilihan jenis reward untuk wizard SPA. */
	public function handle_categories(): \WP_REST_Response {
		$taxonomies = array( 'kategori_jurnal', 'kategori_buku', 'kategori_haki', 'kategori_seminar' );
		$out        = array(
			'success'      => true,
			'jenis_reward' => array(
				array( 'value' => 'artikel', 'label' => 'Artikel / Jurnal' ),
				array( 'value' => 'buku', 'label' => 'Buku' ),
				array( 'value' => 'haki', 'label' => 'HAKI (Hak Kekayaan Intelektual)' ),
				array( 'value' => 'seminar', 'label' => 'Seminar' ),
			),
			// Batas yang dipakai wizard (repeater artikel + total berkas per kiriman).
			'limits'       => array(
				'max_artikel'       => function_exists( 'itsi_reward_max_artikel' ) ? itsi_reward_max_artikel() : 10,
				'max_files_per_item' => 5,
				'max_total_files'   => self::max_total_uploads(),
			),
		);

		foreach ( $taxonomies as $tax ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => false,
				)
			);
			$list  = array();
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$list[] = array(
						'id'    => (int) $term->term_id,
						'name'  => $term->name,
						'slug'  => $term->slug,
						'count' => (int) $term->count,
					);
				}
			}
			$out[ $tax ] = $list;
		}

		return new \WP_REST_Response( $out, 200 );
	}

	/** Periode pengajuan (open/closed) — dipakai wizard SPA & enforcement submit. */
	public function handle_period(): \WP_REST_Response {
		return new \WP_REST_Response( $this->period_status(), 200 );
	}

	/**
	 * Hitung status periode dari option `lp2m_reward_period_start` / `_end`
	 * (format Y-m-d, diatur di LP2M → Settings → Reward).
	 * Kosong = tidak dibatasi (selalu terbuka).
	 */
	private function period_status(): array {
		$start = trim( (string) get_option( 'lp2m_reward_period_start', '' ) );
		$end   = trim( (string) get_option( 'lp2m_reward_period_end', '' ) );
		$today = wp_date( 'Y-m-d' );

		$open    = true;
		$message = 'Masa pengajuan sedang dibuka.';

		if ( '' !== $start && $today < $start ) {
			$open    = false;
			$message = 'Masa pengajuan belum dibuka. Pengajuan dibuka mulai tanggal ' . $start . '.';
		} elseif ( '' !== $end && $today > $end ) {
			$open    = false;
			$message = 'Masa pengajuan telah berakhir pada tanggal ' . $end . '.';
		}

		return array(
			'success' => true,
			'open'    => $open,
			'start'   => $start,
			'end'     => $end,
			'message' => $message,
		);
	}

	public function handle_submit( \WP_REST_Request $request ): \WP_REST_Response {
		// Periode pengajuan — tolak bila di luar jendela yang diatur admin.
		$period = $this->period_status();
		if ( ! $period['open'] ) {
			return new \WP_REST_Response(
				array( 'success' => false, 'closed' => true, 'message' => $period['message'] ),
				403
			);
		}

		$params = $this->sanitize_input( $request->get_params() );
		$errors = $this->validate( $params );

		if ( ! empty( $errors ) ) {
			return new \WP_REST_Response( array( 'success' => false, 'errors' => $errors ), 400 );
		}

		// ── File upload (multipart/form-data) ──
		$files   = $request->get_file_params();
		$uploads = array(); // key => array of attachment IDs (atau WP_Error).
		$nama    = (string) ( $params['nama_dosen'] ?? '' );
		$config  = $this->file_fields();

		// File selain artikel (buku / HAKI / seminar) — pola lama.
		foreach ( $config as $key => $cfg ) {
			if ( in_array( $key, $this->artikel_file_keys(), true ) ) {
				continue;
			}
			$entries = $this->normalize_files( $files, $key );
			if ( empty( $entries ) ) {
				continue;
			}
			$ids = $this->upload_entries( $entries, $cfg, $nama, $errors, $key );
			if ( ! empty( $ids ) ) {
				$uploads[ $key ] = $ids;
			}
		}

		// File artikel: per baris (artikel_files[i][artikel|proposal|bukti]).
		$uploads['artikel'] = array();
		if ( 'multi' === ( $params['artikel_format'] ?? 'legacy' ) && ! empty( $params['artikel'] ) ) {
			$tree = $this->reshape_files( $files['artikel_files'] ?? array() );
			foreach ( array_keys( $params['artikel'] ) as $i ) {
				$node = is_array( $tree[ $i ] ?? null ) ? $tree[ $i ] : array();
				$row  = array(
					'file_artikel'          => $this->upload_entries( $this->file_entry_list( $node['artikel'] ?? array() ), $config['file_artikel'], $nama, $errors, 'artikel.' . $i . '.file_artikel' ),
					'file_proposal_artikel' => $this->upload_entries( $this->file_entry_list( $node['proposal'] ?? array() ), $config['file_proposal_artikel'], $nama, $errors, 'artikel.' . $i . '.file_proposal_artikel' ),
					'bukti_bayar'           => $this->upload_entries( $this->file_entry_list( $node['bukti'] ?? array() ), $config['bukti_bayar'], $nama, $errors, 'artikel.' . $i . '.bukti_bayar', 1 ),
				);

				// File wajib per baris artikel.
				if ( empty( $row['file_artikel'] ) && empty( $errors[ 'artikel.' . $i . '.file_artikel' ] ) ) {
					$errors[ 'artikel.' . $i . '.file_artikel' ] = $config['file_artikel']['label'] . ' wajib diunggah.';
				}
				if ( empty( $row['file_proposal_artikel'] ) && empty( $errors[ 'artikel.' . $i . '.file_proposal_artikel' ] ) ) {
					$errors[ 'artikel.' . $i . '.file_proposal_artikel' ] = $config['file_proposal_artikel']['label'] . ' wajib diunggah.';
				}

				$uploads['artikel'][ $i ] = $row;
			}
		} else {
			// Klien lama: file artikel flat (file_artikel[], file_proposal_artikel[]).
			foreach ( $this->artikel_file_keys() as $key ) {
				$entries = $this->normalize_files( $files, $key );
				if ( empty( $entries ) ) {
					continue;
				}
				$ids = $this->upload_entries( $entries, $config[ $key ], $nama, $errors, $key );
				if ( ! empty( $ids ) ) {
					$uploads[ $key ] = $ids;
				}
			}
		}

		// File wajib bagian lain (kecuali bukti bayar & seluruh bagian seminar).
		$required_files = array( 'cover_depan_buku', 'halaman_isbn', 'sertifikat_haki' );
		foreach ( $required_files as $req ) {
			if ( empty( $uploads[ $req ] ) ) {
				$errors[ $req ] = $config[ $req ]['label'] . ' wajib diunggah.';
			}
		}
		if ( 'multi' !== ( $params['artikel_format'] ?? 'legacy' ) ) {
			// Klien lama: file artikel wajib di level atas.
			foreach ( array( 'file_artikel', 'file_proposal_artikel' ) as $req ) {
				if ( empty( $uploads[ $req ] ) ) {
					$errors[ $req ] = $config[ $req ]['label'] . ' wajib diunggah.';
				}
			}
		}

		if ( ! empty( $errors ) ) {
			// Bersihkan file yang sudah terlanjur terunggah pada request yang gagal.
			$this->cleanup_uploads( $uploads );
			return new \WP_REST_Response( array( 'success' => false, 'errors' => $errors ), 400 );
		}

		$post_id = $this->save_submission( $params, $uploads );
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			$err = is_wp_error( $post_id ) ? $post_id->get_error_message() : 'Gagal menyimpan data.';
			return new \WP_REST_Response( array( 'success' => false, 'message' => $err ), 500 );
		}

		$this->send_admin_email( $params, $post_id );

		return new \WP_REST_Response(
			array(
				'success' => true,
				'message' => 'Pengajuan Reward Jurnal berhasil dikirim.',
				'post_id' => $post_id,
			),
			201
		);
	}

	/* ── Sanitasi & validasi ── */

	private function sanitize_input( array $params ): array {
		$text    = array( 'nama_dosen', 'no_whatsapp', 'judul_artikel', 'judul_buku', 'judul_haki', 'nomor_dokumen_haki', 'penyelenggara_seminar', 'judul_paper_seminar' );
		$urls    = array( 'url_artikel', 'url_buku' );
		$term_ids = array( 'kategori_jurnal_id', 'kategori_buku_id', 'kategori_haki_id', 'kategori_seminar_id' );
		$term_new = array( 'kategori_jurnal_new', 'kategori_buku_new', 'kategori_haki_new', 'kategori_seminar_new' );

		$out = array();
		foreach ( $text as $k ) {
			$out[ $k ] = isset( $params[ $k ] ) && is_string( $params[ $k ] ) ? sanitize_text_field( $params[ $k ] ) : '';
		}
		foreach ( $urls as $k ) {
			$out[ $k ] = isset( $params[ $k ] ) && is_string( $params[ $k ] ) ? esc_url_raw( $params[ $k ] ) : '';
		}
		foreach ( $term_ids as $k ) {
			$out[ $k ] = isset( $params[ $k ] ) ? absint( $params[ $k ] ) : 0;
		}
		foreach ( $term_new as $k ) {
			$out[ $k ] = isset( $params[ $k ] ) && is_string( $params[ $k ] ) ? sanitize_text_field( $params[ $k ] ) : '';
		}
		$jenis = isset( $params['jenis_reward'] ) ? sanitize_text_field( $params['jenis_reward'] ) : '';
		$out['jenis_reward'] = in_array( $jenis, self::JENIS_REWARD, true ) ? $jenis : '';

		// ── Artikel / Jurnal: array multi-baris (repeater) ──
		// Format baru: artikel[i][judul|url|kategori_jurnal_id|kategori_jurnal_new].
		$out['artikel']         = array();
		$out['artikel_format']  = 'legacy';
		if ( isset( $params['artikel'] ) && is_array( $params['artikel'] ) ) {
			$out['artikel_format'] = 'multi';
			foreach ( $params['artikel'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$item = array(
					'judul'                => isset( $row['judul'] ) && is_string( $row['judul'] ) ? sanitize_text_field( $row['judul'] ) : '',
					'url'                  => isset( $row['url'] ) && is_string( $row['url'] ) ? esc_url_raw( $row['url'] ) : '',
					'kategori_jurnal_id'   => isset( $row['kategori_jurnal_id'] ) ? absint( $row['kategori_jurnal_id'] ) : 0,
					'kategori_jurnal_new'  => isset( $row['kategori_jurnal_new'] ) && is_string( $row['kategori_jurnal_new'] ) ? sanitize_text_field( $row['kategori_jurnal_new'] ) : '',
				);
				// Baris kosong (ditinggal dari repeater) tidak ikut divalidasi/disimpan.
				if ( '' === $item['judul'] && '' === $item['url'] && 0 === $item['kategori_jurnal_id'] && '' === $item['kategori_jurnal_new'] ) {
					continue;
				}
				$out['artikel'][] = $item;
			}
		}

		// Klien lama: satu artikel di field datar → bungkus jadi satu baris.
		if ( empty( $out['artikel'] ) && ( '' !== $out['judul_artikel'] || '' !== $out['url_artikel'] ) ) {
			$out['artikel'][] = array(
				'judul'               => $out['judul_artikel'],
				'url'                 => $out['url_artikel'],
				'kategori_jurnal_id'  => (int) $out['kategori_jurnal_id'],
				'kategori_jurnal_new' => (string) $out['kategori_jurnal_new'],
			);
		}

		return $out;
	}

	private function validate( array $params ): array {
		$errors = array();

		// Kategori wajib: terima ID taxonomy ATAU nama baru yang diketik manual.
		$kat_pairs = array(
			'kategori_buku'    => array( $params['kategori_buku_id'] ?? 0, $params['kategori_buku_new'] ?? '' ),
			'kategori_haki'    => array( $params['kategori_haki_id'] ?? 0, $params['kategori_haki_new'] ?? '' ),
			//'kategori_seminar' => opsional.
		);
		foreach ( $kat_pairs as $base => $pair ) {
			if ( empty( $pair[0] ) && '' === trim( (string) $pair[1] ) ) {
				$errors[ $base . '_id' ] = 'Kategori ' . str_replace( 'kategori_', '', $base ) . ' wajib dipilih atau diisi.';
			}
		}

		// Data diri (wajib).
		if ( '' === $params['nama_dosen'] ) {
			$errors['nama_dosen'] = 'Nama dosen wajib diisi.';
		}
		if ( '' === $params['no_whatsapp'] ) {
			$errors['no_whatsapp'] = 'Nomor HP / WhatsApp wajib diisi.';
		}

		// Artikel / Jurnal (wajib, boleh lebih dari satu baris).
		$artikel = is_array( $params['artikel'] ?? null ) ? $params['artikel'] : array();
		if ( empty( $artikel ) ) {
			$errors['artikel'] = 'Minimal satu artikel / jurnal wajib diisi.';
		} elseif ( count( $artikel ) > itsi_reward_max_artikel() ) {
			$errors['artikel'] = 'Maksimal ' . itsi_reward_max_artikel() . ' artikel per pengajuan.';
		} else {
			foreach ( $artikel as $i => $item ) {
				if ( '' === $item['judul'] ) {
					$errors[ 'artikel.' . $i . '.judul' ] = 'Judul artikel wajib diisi.';
				}
				if ( '' === $item['url'] ) {
					$errors[ 'artikel.' . $i . '.url' ] = 'URL artikel wajib diisi.';
				}
				if ( empty( $item['kategori_jurnal_id'] ) && '' === trim( (string) $item['kategori_jurnal_new'] ) ) {
					$errors[ 'artikel.' . $i . '.kategori_jurnal_id' ] = 'Kategori jurnal wajib dipilih atau diisi.';
				}
			}
		}

		// Buku (wajib).
		if ( '' === $params['judul_buku'] ) { $errors['judul_buku'] = 'Judul buku wajib diisi.'; }
		if ( '' === $params['url_buku'] ) { $errors['url_buku'] = 'URL buku wajib diisi.'; }
		// (dicek via $kat_pairs)

		// HAKI (wajib).
		if ( '' === $params['judul_haki'] ) { $errors['judul_haki'] = 'Judul HAKI wajib diisi.'; }
		if ( '' === $params['nomor_dokumen_haki'] ) { $errors['nomor_dokumen_haki'] = 'Nomor dokumen/sertifikat HAKI wajib diisi.'; }
		// (dicek via $kat_pairs)

		// Seminar = opsional (tidak ada field wajib).

		return $errors;
	}

	/* ── File helpers ── */

	private function file_fields(): array {
		return array(
			'file_artikel'          => array( 'max' => 5, 'types' => array( 'pdf' ), 'label' => 'File Artikel' ),
			'file_proposal_artikel' => array( 'max' => 5, 'types' => array( 'pdf' ), 'label' => 'File Proposal Penelitian dari Artikel' ),
			'bukti_bayar'           => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Bukti Bayar' ),
			'cover_depan_buku'      => array( 'max' => 1, 'types' => array( 'pdf' ), 'label' => 'Cover Depan Buku' ),
			'halaman_isbn'          => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Halaman ISBN' ),
			'bukti_bayar_buku'      => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Bukti Bayar Biaya Penerbitan Buku' ),
			'sertifikat_haki'       => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Sertifikat HAKI' ),
			'bukti_bayar_haki'      => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Bukti Pembayaran Biaya Penerbitan HAKI' ),
			'sertifikat_pemateri'   => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Sertifikat Pemateri Seminar' ),
			'dokumentasi_seminar'   => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Dokumentasi Seminar' ),
		);
	}

	/** Normalisasi entry $_FILES (single atau multi `[]`) menjadi array of file. */
	private function normalize_files( array $file_params, string $key ): array {
		if ( empty( $file_params[ $key ] ) ) {
			return array();
		}
		$entry = $file_params[ $key ];

		if ( isset( $entry['name'] ) && is_string( $entry['name'] ) ) {
			$err = (int) ( $entry['error'] ?? UPLOAD_ERR_NO_FILE );
			if ( UPLOAD_ERR_NO_FILE === $err ) {
				return array();
			}
			return array( $entry );
		}

		if ( isset( $entry['name'] ) && is_array( $entry['name'] ) ) {
			$out   = array();
			$count = count( $entry['name'] );
			for ( $i = 0; $i < $count; $i++ ) {
				$out[] = array(
					'name'     => $entry['name'][ $i ] ?? '',
					'type'     => $entry['type'][ $i ] ?? '',
					'tmp_name' => $entry['tmp_name'][ $i ] ?? '',
					'error'    => (int) ( $entry['error'][ $i ] ?? UPLOAD_ERR_NO_FILE ),
					'size'     => (int) ( $entry['size'][ $i ] ?? 0 ),
				);
			}
			return $out;
		}

		return array();
	}

	/** Key file yang menempel per baris artikel. */
	private function artikel_file_keys(): array {
		return array( 'file_artikel', 'file_proposal_artikel', 'bukti_bayar' );
	}

	/**
	 * Ubah struktur $_FILES bersarang (artikel_files[i][artikel][]) menjadi tree
	 * berisi entry file per leaf, mis. [0]['artikel'][0] = entry.
	 */
	private function reshape_files( $node ): array {
		if ( ! is_array( $node ) || ! isset( $node['name'] ) ) {
			return array();
		}
		if ( ! is_array( $node['name'] ) ) {
			return $node; // leaf: satu entry file.
		}
		$out = array();
		foreach ( array_keys( $node['name'] ) as $key ) {
			$child = array();
			foreach ( array( 'name', 'type', 'tmp_name', 'error', 'size' ) as $prop ) {
				$child[ $prop ] = $node[ $prop ][ $key ] ?? '';
			}
			$out[ $key ] = $this->reshape_files( $child );
		}
		return $out;
	}

	/** Normalisasi node hasil reshape_files menjadi daftar entry file. */
	private function file_entry_list( $node ): array {
		if ( ! is_array( $node ) || empty( $node ) ) {
			return array();
		}
		if ( isset( $node['name'] ) && is_string( $node['name'] ) ) {
			return array( $node );
		}
		$out = array();
		foreach ( $node as $item ) {
			if ( is_array( $item ) && isset( $item['name'] ) && is_string( $item['name'] ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * Unggah sekumpulan entry file untuk satu field.
	 *
	 * @return array Attachment IDs (kosong bila tidak ada file / ada error).
	 */
	private function upload_entries( array $entries, array $cfg, string $nama, array &$errors, string $error_key, ?int $max_override = null ): array {
		$entries = array_values(
			array_filter(
				$entries,
				static function ( $entry ) {
					return is_array( $entry ) && UPLOAD_ERR_NO_FILE !== (int) ( $entry['error'] ?? UPLOAD_ERR_NO_FILE );
				}
			)
		);
		if ( empty( $entries ) ) {
			return array();
		}

		$max = $max_override ?? (int) $cfg['max'];
		if ( count( $entries ) > $max ) {
			$errors[ $error_key ] = $cfg['label'] . ' maksimal ' . $max . ' file.';
			return array();
		}

		$ids = array();
		foreach ( $entries as $entry ) {
			$up = $this->handle_file_upload( $entry, $cfg, $nama );
			if ( is_wp_error( $up ) ) {
				$errors[ $error_key ] = $up->get_error_message();
				return array();
			}
			$ids[] = $up;
		}
		return $ids;
	}

	/** Hapus attachment hasil upload yang gagal (termasuk file artikel per baris). */
	private function cleanup_uploads( array $uploads ): void {
		foreach ( $uploads as $value ) {
			if ( is_array( $value ) ) {
				$this->cleanup_uploads( $value );
				continue;
			}
			$id = (int) $value;
			if ( $id > 0 ) {
				wp_delete_attachment( $id, true );
			}
		}
	}

	/** Validasi + simpan satu file ke media library. Return attachment ID atau WP_Error. */
	private function handle_file_upload( array $file, array $cfg, string $nama ): int|\WP_Error {
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_OK !== $error ) {
			if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
				return new \WP_Error( 'upload_too_large', $cfg['label'] . ' melebihi batas server.' );
			}
			return new \WP_Error( 'upload_failed', 'Upload ' . $cfg['label'] . ' gagal (kode ' . $error . ').' );
		}

		$tmp = (string) ( $file['tmp_name'] ?? '' );
		if ( '' === $tmp || ! is_file( $tmp ) || ! is_readable( $tmp ) || ! is_uploaded_file( $tmp ) ) {
			return new \WP_Error( 'upload_invalid', 'File ' . $cfg['label'] . ' tidak valid.' );
		}

		$size = (int) ( $file['size'] ?? 0 );
		if ( $size <= 0 ) {
			return new \WP_Error( 'upload_empty', 'File ' . $cfg['label'] . ' kosong.' );
		}
		if ( $size > self::MAX_UPLOAD_BYTES ) {
			return new \WP_Error( 'upload_too_large', $cfg['label'] . ' maksimal 10 MB.' );
		}

		// Deteksi isi file: PDF (magic bytes) atau gambar (getimagesize).
		$head  = (string) file_get_contents( $tmp, false, null, 0, 5 );
		$is_pdf = ( '%PDF-' === $head );
		$img    = @getimagesize( $tmp );
		$is_img = false !== $img && in_array( (string) ( $img['mime'] ?? '' ), self::IMAGE_MIMES, true );

		// Lapisan kedua (defense-in-depth): deteksi MIME via finfo & tolak tegas
		// tipe berbahaya (PHP/HTML/JS/SVG/shell/executable) — cegah injeksi dari
		// dalam bila server salah menuliskan berkas kiriman.
		if ( function_exists( 'finfo_open' ) ) {
			$finfo     = finfo_open( FILEINFO_MIME_TYPE );
			$mime_type = $finfo ? (string) finfo_file( $finfo, $tmp ) : '';
			if ( $finfo ) {
				finfo_close( $finfo );
			}
			$dangerous = array(
				'application/x-php', 'application/x-httpd-php', 'text/x-php',
				'text/html', 'application/xhtml+xml',
				'application/javascript', 'text/javascript', 'text/x-javascript',
				'image/svg+xml',
				'application/x-sh', 'text/x-shellscript', 'application/x-executable',
				'application/x-msdownload', 'application/x-dosexec',
			);
			if ( '' !== $mime_type && in_array( $mime_type, $dangerous, true ) ) {
				return new \WP_Error( 'upload_dangerous', 'File ' . $cfg['label'] . ' tidak diizinkan (tipe berbahaya).' );
			}
			if ( $is_pdf && '' !== $mime_type && 'application/pdf' !== $mime_type ) {
				return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' bukan PDF asli.' );
			}
			if ( $is_img && '' !== $mime_type && ! in_array( $mime_type, self::IMAGE_MIMES, true ) ) {
				return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' bukan gambar asli.' );
			}
		}

		$allowed_pdf   = in_array( 'pdf', $cfg['types'], true );
		$allowed_image = in_array( 'image', $cfg['types'], true );

		if ( $is_pdf && ! $allowed_pdf ) {
			return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' tidak boleh PDF.' );
		}
		if ( $is_img && ! $allowed_image ) {
			return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' harus PDF.' );
		}
		if ( ! $is_pdf && ! $is_img ) {
			return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' harus PDF' . ( $allowed_image ? ' atau gambar (JPG/PNG)' : '' ) . '.' );
		}

		// Tentukan ekstensi + MIME yang diizinkan untuk wp_handle_upload.
		$ext   = $is_pdf ? 'pdf' : ( ( 'image/png' === (string) ( $img['mime'] ?? '' ) ) ? 'png' : 'jpg' );
		$mimes = array();
		if ( $allowed_pdf ) { $mimes['pdf'] = 'application/pdf'; }
		if ( $allowed_image ) {
			$mimes['jpg|jpeg'] = 'image/jpeg';
			$mimes['png']      = 'image/png';
		}

		$slug      = sanitize_title( $nama );
		$id_suffix = wp_rand( 1000, 9999 );
		$file['name'] = sanitize_file_name( sprintf( 'reward-%s-%s-%d.%s', $slug, $cfg['label'] ? sanitize_title( $cfg['label'] ) : 'file', $id_suffix, $ext ) );

		$moved = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'test_type' => true,
				'mimes'     => $mimes,
			)
		);
		if ( is_wp_error( $moved ) ) {
			return $moved;
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => (string) ( $moved['type'] ?? '' ),
				'post_title'     => $cfg['label'] . ' — ' . $nama,
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$moved['file'],
			0
		);
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			wp_delete_file( (string) ( $moved['file'] ?? '' ) );
			return new \WP_Error( 'upload_failed', 'Gagal menyimpan file ' . $cfg['label'] . '.' );
		}

		$meta = wp_generate_attachment_metadata( $attachment_id, (string) $moved['file'] );
		wp_update_attachment_metadata( $attachment_id, $meta );

		return (int) $attachment_id;
	}

	/* ── Simpan submission ── */

	/**
	 * Tentukan jenis_reward dari bagian yang terisi (frontend tidak lagi mengirim
	 * selector jenis). Prioritas: artikel → buku → HAKI → seminar.
	 */
	private function derive_jenis( array $params ): string {
		$judul_artikel = '';
		if ( ! empty( $params['artikel'] ) && is_array( $params['artikel'] ) ) {
			foreach ( $params['artikel'] as $item ) {
				if ( '' !== (string) ( $item['judul'] ?? '' ) ) {
					$judul_artikel = (string) $item['judul'];
					break;
				}
			}
		}
		if ( '' === $judul_artikel ) {
			$judul_artikel = (string) ( $params['judul_artikel'] ?? '' );
		}
		$judul_buku    = (string) ( $params['judul_buku'] ?? '' );
		$judul_haki    = (string) ( $params['judul_haki'] ?? '' );
		$penyel        = (string) ( $params['penyelenggara_seminar'] ?? '' );
		$judul_paper   = (string) ( $params['judul_paper_seminar'] ?? '' );

		if ( '' !== $judul_artikel ) {
			return 'artikel';
		}
		if ( '' !== $judul_buku ) {
			return 'buku';
		}
		if ( '' !== $judul_haki ) {
			return 'haki';
		}
		if ( '' !== $penyel || '' !== $judul_paper ) {
			return 'seminar';
		}
		return '';
	}

	private function save_submission( array $params, array $uploads ): int|\WP_Error {
		$jenis = $this->derive_jenis( $params );

		// Kategori diketik manual (nama baru) → resolve ke term id.
		// Idempotent: nama yang sudah ada (slug sama) dipakai, jangan diduplikat.
		// (kategori_jurnal di-resolve per baris artikel di bawah.)
		foreach ( array( 'kategori_buku', 'kategori_haki', 'kategori_seminar' ) as $tax ) {
			$new_name = trim( (string) ( $params[ $tax . '_new' ] ?? '' ) );
			if ( '' === $new_name || ( $params[ $tax . '_id' ] ?? 0 ) > 0 ) {
				continue;
			}
			$params[ $tax . '_id' ] = $this->resolve_term_id( $new_name, $tax );
		}

		// ── Artikel / Jurnal: baris + file per baris ──
		$artikel_items = array();
		foreach ( (array) ( $params['artikel'] ?? array() ) as $i => $row ) {
			$term_id  = (int) ( $row['kategori_jurnal_id'] ?? 0 );
			$new_name = trim( (string) ( $row['kategori_jurnal_new'] ?? '' ) );
			if ( $term_id <= 0 && '' !== $new_name ) {
				$term_id = $this->resolve_term_id( $new_name, 'kategori_jurnal' );
			}

			$row_uploads = is_array( $uploads['artikel'][ $i ] ?? null ) ? $uploads['artikel'][ $i ] : array();

			$artikel_items[] = array(
				'judul'                 => (string) ( $row['judul'] ?? '' ),
				'url'                   => (string) ( $row['url'] ?? '' ),
				'kategori_jurnal_id'    => $term_id,
				'file_artikel'          => $row_uploads['file_artikel'] ?? array(),
				'file_proposal_artikel' => $row_uploads['file_proposal_artikel'] ?? array(),
				'bukti_bayar'           => $row_uploads['bukti_bayar'] ?? array(),
			);
		}
		// Klien lama: file flat di level atas → tempel ke baris pertama.
		if ( ! empty( $artikel_items ) && empty( $uploads['artikel'] ) ) {
			foreach ( $this->artikel_file_keys() as $key ) {
				if ( ! empty( $uploads[ $key ] ) ) {
					$artikel_items[0][ $key ] = $uploads[ $key ];
				}
			}
		}

		$title = trim( 'Pengajuan Reward — ' . $params['nama_dosen'] );

		$post_id = wp_insert_post(
			array(
				'post_type'   => 'reward_jurnal',
				'post_status' => 'publish',
				'post_title'  => '' !== $title ? $title : 'Pengajuan Reward Jurnal',
			)
		);
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return is_wp_error( $post_id ) ? $post_id : new \WP_Error( 'save_failed', 'Gagal membuat data.' );
		}

		// Teks & URL (artikel ditangani itsi_reward_set_artikel_items).
		foreach ( array( 'nama_dosen', 'no_whatsapp', 'judul_buku', 'url_buku', 'judul_haki', 'nomor_dokumen_haki', 'penyelenggara_seminar', 'judul_paper_seminar' ) as $k ) {
			if ( '' !== $params[ $k ] ) {
				update_post_meta( $post_id, $k, $params[ $k ] );
			}
		}
		update_post_meta( $post_id, 'jenis_reward', $jenis );
		update_post_meta( $post_id, '_status', 'submitted' );
		update_post_meta( $post_id, '_reg_no', 'RW' . current_time( 'YmdHis' ) );

		// Artikel / Jurnal: array multi-baris + sinkron meta datar baris pertama
		// (judul_artikel, url_artikel, file_artikel(_ids), …) & term kategori jurnal.
		itsi_reward_set_artikel_items( (int) $post_id, $artikel_items );

		// Taxonomy term (by ID) — kategori dinamis.
		$tax_map = array(
			'kategori_buku'     => $params['kategori_buku_id'] ?? 0,
			'kategori_haki'     => $params['kategori_haki_id'] ?? 0,
			'kategori_seminar'  => $params['kategori_seminar_id'] ?? 0,
		);
		foreach ( $tax_map as $tax => $term_id ) {
			if ( $term_id > 0 ) {
				wp_set_object_terms( $post_id, array( (int) $term_id ), $tax );
			}
		}

		// File non-artikel → meta (key + _ids) via helper yang sama dengan REST/metabox.
		foreach ( $uploads as $key => $ids ) {
			if ( 'artikel' === $key || ! is_array( $ids ) ) {
				continue;
			}
			if ( function_exists( 'itsi_reward_write_file_meta' ) ) {
				itsi_reward_write_file_meta( $post_id, $key, $ids );
			} else {
				update_post_meta( $post_id, $key, (int) $ids[0] );
				update_post_meta( $post_id, $key . '_ids', array_map( 'intval', $ids ) );
			}
		}

		return (int) $post_id;
	}

	/**
	 * Resolve nama kategori baru menjadi term ID (idempotent: pakai term yang ada
	 * bila slug/nama sama, jangan duplikat).
	 */
	private function resolve_term_id( string $name, string $tax ): int {
		$name = trim( $name );
		if ( '' === $name ) {
			return 0;
		}

		$existing = get_term_by( 'name', $name, $tax );
		if ( $existing && ! is_wp_error( $existing ) ) {
			return (int) $existing->term_id;
		}

		$created = wp_insert_term( $name, $tax );
		if ( is_wp_error( $created ) ) {
			// Term_exists (race dalam satu request) → ambil term yang ada.
			$term_id = (int) ( $created->get_error_data()['term_id'] ?? 0 );
			if ( ! $term_id ) {
				$existing = get_term_by( 'name', $name, $tax );
				$term_id  = $existing && ! is_wp_error( $existing ) ? (int) $existing->term_id : 0;
			}
			return $term_id;
		}

		return (int) $created['term_id'];
	}

	private function send_admin_email( array $params, int $post_id ): void {
		$admin_email = get_option( 'lp2m_site_admin_email' ) ?: get_option( 'admin_email' );
		if ( ! $admin_email ) {
			return;
		}

		$jenis = $this->derive_jenis( $params );
		$lines = array(
			'Pengajuan Reward Jurnal baru telah masuk.',
			'',
			'Nama Dosen: ' . $params['nama_dosen'],
			'No. WhatsApp: ' . $params['no_whatsapp'],
			'Jenis Karya: ' . ( '' !== $jenis ? $jenis : '-' ),
		);
		if ( ! empty( $params['artikel'] ) && is_array( $params['artikel'] ) ) {
			$titles = array();
			foreach ( $params['artikel'] as $item ) {
				if ( '' !== (string) ( $item['judul'] ?? '' ) ) {
					$titles[] = (string) $item['judul'];
				}
			}
			if ( ! empty( $titles ) ) {
				$lines[] = 'Artikel / Jurnal (' . count( $titles ) . '):';
				foreach ( $titles as $n => $t ) {
					$lines[] = '  ' . ( $n + 1 ) . '. ' . $t;
				}
			}
		} elseif ( '' !== $params['judul_artikel'] ) {
			$lines[] = 'Judul Artikel: ' . $params['judul_artikel'];
		}
		if ( '' !== $params['judul_buku'] ) {
			$lines[] = 'Judul Buku: ' . $params['judul_buku'];
		}
		if ( '' !== $params['judul_haki'] ) {
			$lines[] = 'Judul HAKI: ' . $params['judul_haki'];
		}
		if ( '' !== $params['judul_paper_seminar'] ) {
			$lines[] = 'Judul Paper: ' . $params['judul_paper_seminar'];
		}
		$lines[] = '';
		$lines[] = 'Lihat di admin: ' . admin_url( 'post.php?post=' . $post_id . '&action=edit' );

		wp_mail( $admin_email, '[LP2M] Pengajuan Reward Jurnal baru', implode( "\n", $lines ) );
	}
}

( new ITSI_LP2M_Reward_Receiver() )->init();