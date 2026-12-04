<?php
/**
 * Runway button and form.
 *
 * @var int    $product_id
 * @var string $login_url
 * @var int    $retention_days
 * @var string $consultation_url
 */
defined( 'ABSPATH' ) || exit;
?>
<div class="br-runway" data-product="<?php echo esc_attr( $product_id ); ?>">
	<button type="button" class="br-open button alt wp-element-button">Δες το πάνω σου στην πασαρέλα</button>

	<div class="br-panel" hidden>
		<?php if ( ! is_user_logged_in() ) : ?>
			<p>Για να φτιάξουμε την πασαρέλα σου χρειάζεται <a href="<?php echo esc_url( $login_url ); ?>">σύνδεση ή εγγραφή</a>. Έτσι κρατάμε τις φωτογραφίες σου ιδιωτικές και μπορείς να τις σβήσεις όποτε θέλεις.</p>
		<?php else : ?>
			<form class="br-form" novalidate>
				<input type="hidden" name="product_id" value="<?php echo esc_attr( $product_id ); ?>">

				<p class="br-remaining" aria-live="polite"></p>

				<div class="br-saved" hidden>
					<p>Έχουμε ήδη τις διαστάσεις και τις φωτογραφίες σου. <button type="button" class="br-link br-change">Αλλαγή</button></p>
				</div>

				<fieldset class="br-new">
					<legend>Οι διαστάσεις σου (σε εκατοστά)</legend>
					<div class="br-grid">
						<label>Ύψος <input type="number" name="measurements[height]" min="135" max="200" step="1" required></label>
						<label>Στήθος <input type="number" name="measurements[bust]" min="65" max="160" step="0.5" required></label>
						<label>Μέση <input type="number" name="measurements[waist]" min="50" max="150" step="0.5" required></label>
						<label>Γοφοί <input type="number" name="measurements[hips]" min="70" max="170" step="0.5" required></label>
					</div>
					<p class="br-hint">Μέτρα με μεζούρα, πάνω από λεπτά ρούχα: στήθος στο φαρδύτερο σημείο, μέση στο στενότερο, γοφούς στο φαρδύτερο.</p>

					<label class="br-file">Φωτογραφίες προσώπου (1 έως 3, μπροστά, με καλό φως)
						<input type="file" name="faces[]" accept="image/jpeg,image/png,image/webp" multiple required>
					</label>
					<label class="br-file">Ολόσωμη φωτογραφία (προαιρετικά, για πιο πιστό σώμα)
						<input type="file" name="full_body" accept="image/jpeg,image/png,image/webp">
					</label>
				</fieldset>

				<label class="br-check"><input type="checkbox" name="consent" value="1" required>
					Συμφωνώ να χρησιμοποιηθούν οι φωτογραφίες και οι διαστάσεις μου μόνο για να δημιουργηθεί με τεχνητή νοημοσύνη η εικόνα και το βίντεο της πασαρέλας μου. Στέλνονται για επεξεργασία στον πάροχο AI και διαγράφονται αυτόματα σε <?php echo esc_html( $retention_days ); ?> ημέρες ή νωρίτερα αν το ζητήσω.
				</label>
				<label class="br-check"><input type="checkbox" name="adult" value="1" required>
					Είμαι άνω των 18 και οι φωτογραφίες είναι δικές μου.
				</label>

				<button type="submit" class="button alt wp-element-button br-submit">Φτιάξε την πασαρέλα μου</button>
				<p class="br-error" role="alert" hidden></p>
			</form>

			<div class="br-progress" hidden aria-live="polite">
				<div class="br-spinner" aria-hidden="true"></div>
				<p class="br-progress-text"></p>
			</div>

			<div class="br-result" hidden>
				<video class="br-video" controls playsinline loop muted></video>
				<img class="br-image" alt="Εσύ με το νυφικό">
				<p class="br-ai-label">Δημιουργήθηκε με τεχνητή νοημοσύνη. Η εικόνα είναι ενδεικτική: η εφαρμογή και οι λεπτομέρειες του υφάσματος μπορεί να διαφέρουν.</p>
				<p class="br-size"></p>
				<?php if ( $consultation_url ) : ?>
					<p><a class="button" href="<?php echo esc_url( $consultation_url ); ?>">Κλείσε δωρεάν βιντεοκλήση για το μέγεθος</a></p>
				<?php endif; ?>
			</div>

			<p class="br-privacy"><button type="button" class="br-link br-delete">Σβήσε τώρα τις φωτογραφίες και τα βίντεό μου</button></p>
		<?php endif; ?>
	</div>
</div>
