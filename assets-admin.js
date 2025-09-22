jQuery(function($){
  // Copy shortcode buttons
  $(document).on('click', '.prc-copy', function(e){
    e.preventDefault();
    const txt = $(this).data('copy');
    if (!txt) return;
    if (navigator.clipboard && navigator.clipboard.writeText){
      navigator.clipboard.writeText(txt).then(()=>{
        const b=$(this); b.text('Copied!'); setTimeout(()=>b.text('Copy'),1200);
      });
    }
  });
});