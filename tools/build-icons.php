<?php
// Original typographic app icons; no external image service or private material.
$root=dirname(__DIR__);
foreach ([192,512] as $size) {
    $image=imagecreatetruecolor($size,$size);
    imagefill($image,0,0,imagecolorallocate($image,234,167,23));
    $font=$root.'/public/fonts/bankgothic-russ-medium.ttf';
    $fontSize=$size*0.36;$box=imagettfbbox($fontSize,0,$font,'IC');
    imagettftext($image,$fontSize,0,(int)(($size-($box[2]-$box[0]))/2),(int)(($size-($box[5]-$box[1]))/2),imagecolorallocate($image,45,43,38),$font,'IC');
    imagepng($image,$root.'/public/icons/icon-'.$size.'.png');imagedestroy($image);
}
