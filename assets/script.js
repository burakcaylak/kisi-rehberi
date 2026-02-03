/**
 * Kişi Rehberi v1.5.0
 */
(function($){
'use strict';

var trMap={'İ':'i','ı':'i','I':'i','Ğ':'g','ğ':'g','Ü':'u','ü':'u','Ş':'s','ş':'s','Ö':'o','ö':'o','Ç':'c','ç':'c'};
function norm(s){if(!s)return'';return String(s).replace(/[İıIĞğÜüŞşÖöÇç]/g,function(c){return trMap[c]||c;}).toLowerCase();}

$(document).ready(function(){
    // AJAX Search Widget - Hata mesajı yok
    var cache={},ajaxReq=null,debounce;
    
    $(document).on('input','.kisi-arama-input',function(){
        var $i=$(this),$w=$i.closest('.kisi-rehberi-arama-embed'),$iw=$i.closest('.kisi-arama-input-wrapper'),$s=$w.find('.kisi-arama-sonuclar'),q=$i.val().trim(),n=$i.data('nonce');
        
        clearTimeout(debounce);
        if(ajaxReq){ajaxReq.abort();ajaxReq=null;}
        $iw.removeClass('searching');
        
        if(q.length<2){$s.hide().empty();return;}
        
        var key=norm(q);
        if(cache[key]){render($s,cache[key]);return;}
        
        $iw.addClass('searching');
        debounce=setTimeout(function(){
            ajaxReq=$.ajax({
                url:(typeof kisiRehberiAjax!=='undefined')?kisiRehberiAjax.ajaxurl:'/wp-admin/admin-ajax.php',
                type:'POST',
                data:{action:'kisi_rehberi_arama',arama:q,nonce:n},
                success:function(r){
                    ajaxReq=null;
                    $iw.removeClass('searching');
                    if(r&&r.success){
                        cache[key]=r.data;
                        render($s,r.data);
                    }else{
                        $s.hide();
                    }
                },
                error:function(xhr,status){
                    ajaxReq=null;
                    $iw.removeClass('searching');
                    if(status!=='abort'){
                        $s.hide();
                    }
                }
            });
        },150);
    });
    
    function render($s,data){
        if(data&&data.length>0){
            var h='';
            $.each(data,function(i,k){
                h+='<a href="'+(k.profile_url||'#')+'" class="kisi-arama-sonuc">';
                h+='<div class="kisi-sonuc-avatar"><img src="'+(k.avatar_url||'')+'" style="border-radius:50%!important"/></div>';
                h+='<div class="kisi-sonuc-bilgi"><div class="kisi-sonuc-isim">'+(k.display_name||'')+'</div>';
                if(k.bolum||k.unvan)h+='<div class="kisi-sonuc-detay">'+(k.bolum||'')+(k.bolum&&k.unvan?' - ':'')+(k.unvan||'')+'</div>';
                if(k.dahili)h+='<div class="kisi-sonuc-dahili">📞 '+k.dahili+'</div>';
                h+='</div></a>';
            });
            $s.html(h).show();
        }else{
            $s.html('<div class="kisi-arama-bos">Sonuç bulunamadı</div>').show();
        }
    }
    
    $(document).on('click',function(e){if(!$(e.target).closest('.kisi-rehberi-arama-embed').length)$('.kisi-arama-sonuclar').hide();});
    $(document).on('focus','.kisi-arama-input',function(){var $s=$(this).closest('.kisi-rehberi-arama-embed').find('.kisi-arama-sonuclar');if($s.children().length>0&&$s.find('.kisi-arama-sonuc').length>0)$s.show();});
});
})(jQuery);
