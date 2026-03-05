{{-- =========================================================
   GLOBAL LIBRARIES
========================================================= --}}
<script src="{{ asset('assets/js/jquery-3.6.0.min.js') }}"></script>
<script src="{{ asset('assets/js/bootstrap/bootstrap.bundle.min.js') }}"></script>

<script src="{{ asset('assets/js/icons/feather-icon/feather.min.js') }}"></script>
<script src="{{ asset('assets/js/icons/feather-icon/feather-icon.js') }}"></script>

<script src="{{ asset('assets/js/scrollbar/simplebar.js') }}"></script>
<script src="{{ asset('assets/js/scrollbar/custom.js') }}"></script>

<script src="{{ asset('assets/js/config.js') }}"></script>
<script src="{{ asset('assets/js/sidebar-menu.js') }}"></script>

<script src="{{ asset('assets/js/datatable/datatables/jquery.dataTables.min.js') }}"></script>
<script src="{{ asset('assets/js/datatable/datatables/jquery.sparkline2.1.2.js') }}"></script>
<script src="{{ asset('assets/js/datatable/datatables/datatable.custom.js') }}"></script>

<script src="{{ asset('assets/js/tooltip-init.js') }}"></script>

<script src="{{ asset('assets/js/editor/ckeditor/ckeditor.js') }}"></script>
<script src="{{ asset('assets/js/editor/ckeditor/adapters/jquery.js') }}"></script>
<script src="{{ asset('assets/js/editor/ckeditor/styles.js') }}"></script>
<script src="{{ asset('assets/js/editor/ckeditor/ckeditor.custom.js') }}"></script>


{{-- =========================================================
   GOOGLE MAPS (OPTIONAL)
========================================================= --}}
<script async defer
src="https://maps.googleapis.com/maps/api/js?key={{ env('GOOGLE_MAPS_API_KEY') }}&callback=initMap&libraries=places,marker&v=weekly">
</script>


{{-- =========================================================
   SWEETALERT
========================================================= --}}
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>


{{-- =========================================================
   TEMPLATE CORE
========================================================= --}}
<script src="{{ asset('assets/js/script.js') }}"></script>
<script src="{{ asset('assets/js/theme-customizer/customizer.js') }}"></script>



{{-- =========================================================
   GLOBAL AJAX SYSTEM
========================================================= --}}
<script>
document.addEventListener("DOMContentLoaded", function(){

    const csrf = document.querySelector('meta[name="csrf-token"]').content;


    /* ======================================================
       GLOBAL AJAX FORM SUBMIT
    ====================================================== */
    document.addEventListener("submit", async function(e){

        const form = e.target.closest("form.ajax-form");
        if(!form) return;

        e.preventDefault();

        const btn = form.querySelector('[type="submit"]');
        let original = "";

        if(btn){
            original = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Saving...`;
        }

        try{
            const res = await fetch(form.action,{
                method: form.method || "POST",
                body: new FormData(form),
                headers:{
                    "X-CSRF-TOKEN": csrf,
                    "Accept": "application/json"
                }
            });

            const data = await res.json();

            if(res.ok && data.success !== false){

                await Swal.fire({
                    icon:"success",
                    title:"Success",
                    text:data.message ?? "Saved successfully",
                    timer:1600,
                    showConfirmButton:false
                });

                if(data.redirect){
                    window.location.href = data.redirect;
                }else{
                    location.reload();
                }

            }else{

                let msg = data.message ?? "Validation failed";

                if(data.errors){
                    msg = Object.values(data.errors).flat().join("<br>");
                }

                Swal.fire("Error", msg, "error");
            }

        }catch(err){
            Swal.fire("Error","Server not responding","error");
        }

        if(btn){
            btn.disabled = false;
            btn.innerHTML = original;
        }

    });



    /* ======================================================
       GLOBAL DELETE BUTTON
    ====================================================== */
    document.addEventListener("click", async function(e){

        const btn = e.target.closest(".btn-delete-ajax");
        if(!btn) return;

        e.preventDefault();

        const url = btn.dataset.url || btn.href;

        const confirm = await Swal.fire({
            title:"Are you sure?",
            text:"This action cannot be undone",
            icon:"warning",
            showCancelButton:true,
            confirmButtonColor:"#d33",
            confirmButtonText:"Yes delete"
        });

        if(!confirm.isConfirmed) return;

        try{

            const res = await fetch(url,{
                method:"DELETE",
                headers:{
                    "X-CSRF-TOKEN": csrf,
                    "Accept":"application/json"
                }
            });

            if(res.ok){

                await Swal.fire("Deleted","Record removed","success");

                const row = btn.closest("tr");
                if(row) row.remove();
                else location.reload();

            }else{
                Swal.fire("Error","Delete failed","error");
            }

        }catch{
            Swal.fire("Error","Server error","error");
        }

    });



    /* ======================================================
       GLOBAL SELECT ALL CHECKBOX SYSTEM
    ====================================================== */
    document.addEventListener("change", function(e){

        if(e.target.id === "select-all"){
            document.querySelectorAll(".row-checkbox")
                .forEach(cb => cb.checked = e.target.checked);
        }

    });



    /* ======================================================
       GLOBAL BULK DELETE BUTTON
    ====================================================== */
    document.addEventListener("click", async function(e){

        const btn = e.target.closest(".bulk-delete-btn");
        if(!btn) return;

        const url = btn.dataset.url;

        const ids = [...document.querySelectorAll(".row-checkbox:checked")]
            .map(cb=>cb.value);

        if(!ids.length){
            Swal.fire("Select at least one item","","warning");
            return;
        }

        const confirm = await Swal.fire({
            title:"Delete selected?",
            icon:"warning",
            showCancelButton:true,
            confirmButtonColor:"#d33"
        });

        if(!confirm.isConfirmed) return;

        const res = await fetch(url,{
            method:"POST",
            headers:{
                "X-CSRF-TOKEN": csrf,
                "Accept":"application/json"
            },
            body:new URLSearchParams({ids})
        });

        if(res.ok){
            await Swal.fire("Deleted","","success");
            location.reload();
        }else{
            Swal.fire("Error","Bulk delete failed","error");
        }

    });



});
</script>



{{-- =========================================================
   PAGE LEVEL SCRIPTS
========================================================= --}}
@stack('scripts')
